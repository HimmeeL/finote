<?php
/**
 * Requests from Finote's server to other services over HTTPS (the email script, Google sign-in).
 */

/**
 * POST $body and return [HTTP status, response body]; status 0 = no answer at all.
 * $follow: follow a redirect (Apps Script answers a POST with a redirect to the result, which is
 * then fetched with GET). Off for everything else, so a body is never sent anywhere unexpected.
 */
function http_post(string $url, string $body, string $contentType, bool $follow = false): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => ['Content-Type: ' . $contentType, 'Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 25,
        ]);
        // Windows (the desktop app): Laragon's php.ini points curl at a certificate file that doesn't
        // exist on this laptop, so every HTTPS call failed. Windows' own certificate store is used
        // instead; certificates are still fully checked.
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
            curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
        }
        $res = curl_exec($ch);
        if ($res === false) {
            error_log('Finote http: ' . parse_url($url, PHP_URL_HOST) . ': ' . curl_error($ch));
        }
        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string) $res];
    }
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: $contentType\r\nAccept: application/json\r\n",
        'content' => $body, 'timeout' => 25, 'ignore_errors' => true, 'follow_location' => $follow ? 1 : 0, 'max_redirects' => 4]]);
    $res = @file_get_contents($url, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {   // the last status line is the final answer
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $status = (int) $m[1];
        }
    }
    return [$status, (string) $res];
}
