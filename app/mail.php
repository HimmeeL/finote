<?php
/**
 * Email. Render's free plan blocks the email (SMTP) ports, so Finote sends over HTTPS through a
 * small Google Apps Script web app that runs in a Gmail account (mail/finote-mailer.gs, steps in
 * README). Settings: MAIL_SCRIPT_URL and MAIL_SCRIPT_SECRET (Render -> Environment, or
 * config/local.php). The script writes the email itself and only accepts a 6-digit code, so even
 * someone who learned the secret could not send other mail from that Gmail account.
 */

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

/** Email a password reset code. True when the mail service took it. */
function mail_reset_code(string $to, string $code, int $minutes): bool
{
    $m = (array) config('mail', []);
    if (($m['driver'] ?? '') === 'log') {   // tests on this computer: nothing leaves it
        $line = json_encode(['to' => $to, 'code' => $code, 'minutes' => $minutes, 'at' => now_dt()]) . "\n";
        return @file_put_contents((string) $m['log_file'], $line, FILE_APPEND | LOCK_EX) !== false;
    }
    [$status, $body] = mail_post_json((string) $m['script_url'],
        ['secret' => (string) $m['secret'], 'to' => $to, 'code' => $code, 'minutes' => $minutes]);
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
    $json = (string) json_encode($data);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $json,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,   // after the POST, the redirect is fetched with GET
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 25,
        ]);
        $body = curl_exec($ch);
        if ($body === false) {
            error_log('Finote mail: ' . curl_error($ch));
        }
        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string) $body];
    }
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\n",
        'content' => $json, 'timeout' => 25, 'ignore_errors' => true, 'follow_location' => 1, 'max_redirects' => 4]]);
    $body = @file_get_contents($url, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {   // the last status line is the final answer
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $status = (int) $m[1];
        }
    }
    return [$status, (string) $body];
}
