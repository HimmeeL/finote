<?php
/**
 * "Forgot password" by email: a 6-digit code.
 *
 * - Stored only as a password_hash (bcrypt): a copy of the table doesn't give the codes away.
 * - Works for RESET_CODE_MINUTES and once. A new code ends the older ones.
 * - At most RESET_CODE_TRIES guesses per code. A guess is counted before the code is checked,
 *   so guesses sent at the same moment can't get past the limit.
 * - At most 3 codes per account per 15 minutes, and RESET_CODES_PER_DAY emails a day in total
 *   (Gmail's limit for Apps Script is 100).
 * - Changing the password ends every session and "Remember me" of the account (they are tied to
 *   the password).
 */
const RESET_CODE_MINUTES = 10;
const RESET_CODE_TRIES = 5;
const RESET_CODES_PER_DAY = 90;

/** Codes made in the last 24 hours (all accounts). */
function reset_codes_today(): int
{
    return (int) auto_q('reset_codes', 'SELECT COUNT(*) FROM reset_codes WHERE created_at > ?',
        [date('Y-m-d H:i:s', time() - 86400)])->fetchColumn();
}

/**
 * A new code for this account (older ones stop working). Returns [row id, code], or null when the
 * account asked too often (the page then says nothing different, so it doesn't reveal accounts).
 */
function reset_code_issue(int $userId): ?array
{
    $now = time();
    $recent = (int) auto_q('reset_codes', 'SELECT COUNT(*) FROM reset_codes WHERE user_id = ? AND created_at > ?',
        [$userId, date('Y-m-d H:i:s', $now - 900)])->fetchColumn();
    if ($recent >= 3) {
        return null;
    }
    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    q('UPDATE reset_codes SET expires_at = ? WHERE user_id = ? AND used_at IS NULL AND expires_at > ?', [now_dt(), $userId, now_dt()]);
    $id = insert_id('INSERT INTO reset_codes (user_id, code_hash, expires_at, created_at) VALUES (?, ?, ?, ?)',
        [$userId, password_hash($code, PASSWORD_DEFAULT), date('Y-m-d H:i:s', $now + RESET_CODE_MINUTES * 60), now_dt()]);
    q('DELETE FROM reset_codes WHERE created_at < ?', [date('Y-m-d H:i:s', $now - 2 * 86400)]);   // tidy up
    return [$id, $code];
}

/**
 * Check a code and, when it is right, set the new password. The code is claimed first inside the
 * same transaction, so it works once even if the form is sent twice at the same moment.
 */
function reset_code_use(int $userId, string $code, string $newPassword): bool
{
    $r = auto_q('reset_codes', 'SELECT id, code_hash FROM reset_codes WHERE user_id = ? AND used_at IS NULL AND expires_at > ? ORDER BY id DESC LIMIT 1',
        [$userId, now_dt()])->fetch();
    if (!$r || !preg_match('/^\d{6}$/', $code)) {
        return reset_code_dummy();
    }
    $try = q('UPDATE reset_codes SET attempts = attempts + 1 WHERE id = ? AND used_at IS NULL AND attempts < ?', [$r['id'], RESET_CODE_TRIES]);
    if ($try->rowCount() !== 1 || !password_verify($code, (string) $r['code_hash'])) {
        return false;
    }
    $done = db_transaction(function () use ($r, $userId, $newPassword): bool {
        $now = now_dt();
        $claim = q('UPDATE reset_codes SET used_at = ? WHERE id = ? AND used_at IS NULL AND expires_at > ?', [$now, $r['id'], $now]);
        if ($claim->rowCount() !== 1) {
            return false;
        }
        q('UPDATE users SET password = ? WHERE id = ?', [password_hash($newPassword, PASSWORD_DEFAULT), $userId]);
        q('UPDATE reset_codes SET expires_at = ? WHERE user_id = ? AND used_at IS NULL', [$now, $userId]);   // any other code ends too
        return true;
    });
    if ($done) {
        remember_try(fn () => remember_forget_all($userId));   // "Remember me" ends on every device
        remember_try(fn () => ai_forget_all($userId));         // and AI apps connect again
    }
    return $done;
}

/** Same work as checking a real code (an email without an account or code takes as long). */
function reset_code_dummy(): bool
{
    password_verify('000000', '$2y$10$usesomesillystringforsaltOh7l7bW1vRgAhT0cVnXVYwB8DpxhkAm');
    return false;
}
