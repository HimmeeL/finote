<?php
/**
 * Requests from Finote's server to other services over HTTPS (the email script, Google sign-in,
 * exchange rates, the owner's Hyperliquid balance).
 */

const HTTP_AGENT = 'php-curl';   // some services refuse requests without any name; this says nothing about Finote or its users

/** Finote's own test suite only: a stand-in for a service on this computer. Ignored unless it is http://127.0.0.1:port. */
function http_test_server(string $service): string
{
    $t = (string) (((array) config($service, []))['test_server'] ?? '');
    return preg_match('#^http://127\.0\.0\.1:\d{2,5}$#', $t) ? $t : '';
}

/** GET $url: [HTTP status, response body]; status 0 = no answer in time. */
function http_get(string $url): array
{
    return http_all([['url' => $url]])[0];
}

/**
 * Several requests at the same time, each [url, json => a JSON body to POST (none: GET)], with short
 * limits because a page is waiting: $connect seconds to connect, 5 in all. Same keys back:
 * [status, body]. Redirects are not followed.
 */
function http_all(array $requests, int $connect = 2): array
{
    $out = [];
    if (!function_exists('curl_multi_init')) {
        foreach ($requests as $k => $r) {
            $post = isset($r['json']);
            $http_response_header = [];
            $res = @file_get_contents($r['url'], false, stream_context_create(['http' => ['method' => $post ? 'POST' : 'GET',
                'header' => ($post ? "Content-Type: application/json\r\n" : '') . "Accept: application/json\r\nUser-Agent: " . HTTP_AGENT . "\r\n",
                'content' => $r['json'] ?? '', 'timeout' => 5, 'ignore_errors' => true, 'follow_location' => 0]]));
            $out[$k] = [preg_match('#^HTTP/\S+\s+(\d{3})#', $http_response_header[0] ?? '', $m) ? (int) $m[1] : 0, (string) $res];
        }
        return $out;
    }
    $all = curl_multi_init();
    $handles = [];
    foreach ($requests as $k => $r) {
        $ch = curl_init($r['url']);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => $connect,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_ENCODING       => '',
            CURLOPT_USERAGENT      => HTTP_AGENT,
            CURLOPT_HTTPHEADER     => array_merge(['Accept: application/json'], isset($r['json']) ? ['Content-Type: application/json'] : []),
        ]);
        if (isset($r['json'])) {
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $r['json']]);
        }
        http_windows_certificates($ch);
        curl_multi_add_handle($all, $ch);
        $handles[$k] = $ch;
    }
    do {
        $state = curl_multi_exec($all, $running);
        if ($running) {
            curl_multi_select($all, 0.5);
        }
    } while ($running && $state === CURLM_OK);
    while ($done = curl_multi_info_read($all)) {
        if ($done['result'] !== CURLE_OK) {
            // the host only: an address may say something about the user
            error_log('Finote http: ' . parse_url(curl_getinfo($done['handle'], CURLINFO_EFFECTIVE_URL), PHP_URL_HOST) . ': ' . curl_strerror($done['result']));
        }
    }
    foreach ($handles as $k => $ch) {
        $out[$k] = [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string) curl_multi_getcontent($ch)];
        curl_multi_remove_handle($all, $ch);
    }
    curl_multi_close($all);
    return $out;
}

/**
 * Windows (a copy on a laptop): Laragon's php.ini points curl at a certificate file that doesn't exist
 * on this laptop, so every HTTPS call failed. Windows' own certificate store is used instead;
 * certificates are still fully checked.
 */
function http_windows_certificates(CurlHandle $ch): void
{
    if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
        curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
    }
}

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
        http_windows_certificates($ch);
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
