<?php
/**
 * Email. Render's free plan blocks the email (SMTP) ports, so Finote sends over HTTPS through a
 * small Google Apps Script web app that runs in a Gmail account (mail/finote-mailer.gs, steps in
 * README). Settings: MAIL_SCRIPT_URL and MAIL_SCRIPT_SECRET (Render -> Environment, or
 * config/local.php). The script writes the email itself and only accepts a 6-digit code, so even
 * someone who learned the secret could not send other mail from that Gmail account.
 */

require_once __DIR__ . '/http.php';

/** True when Finote can send email. */
function mail_ready(): bool
{
    $m = (array) config('mail', []);
    if (($m['driver'] ?? '') === 'log') {
        return (string) ($m['log_file'] ?? '') !== '';
    }
    return str_starts_with((string) ($m['script_url'] ?? ''), 'https://script.google.com/macros/s/')
        && strlen((string) ($m['secret'] ?? '')) >= 24;
}

/** Email a password reset code, in the chosen language (en, id). True when the mail service took it. */
function mail_reset_code(string $to, string $code, int $minutes): bool
{
    $m = (array) config('mail', []);
    if (($m['driver'] ?? '') === 'log') {   // tests on this computer: nothing leaves it
        $line = json_encode(['to' => $to, 'code' => $code, 'minutes' => $minutes, 'lang' => lang(), 'at' => now_dt()]) . "\n";
        return @file_put_contents((string) $m['log_file'], $line, FILE_APPEND | LOCK_EX) !== false;
    }
    [$status, $body] = mail_post_json((string) $m['script_url'],
        ['secret' => (string) $m['secret'], 'to' => $to, 'code' => $code, 'minutes' => $minutes, 'lang' => lang()]);
    $res = json_decode($body, true);
    if ($status === 200 && is_array($res) && ($res['ok'] ?? false) === true) {
        return true;
    }
    $why = is_array($res) && isset($res['error']) ? (string) $res['error'] : mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags($body))), 0, 160);
    error_log('Finote mail: not sent (HTTP ' . $status . ': ' . $why . ')');
    return false;
}

/**
 * POST JSON and follow the redirect Apps Script answers with (302 to script.googleusercontent.com,
 * where the result waits). Returns [HTTP status, body].
 */
function mail_post_json(string $url, array $data): array
{
    return http_post($url, (string) json_encode($data), 'application/json', true);
}
