<?php
/**
 * An AI app introduces itself before it sends the user to "Allow access" (Dynamic Client
 * Registration, RFC 7591). Nothing is stored: the client_id carries the app's name and return
 * addresses, which are checked again whenever it is used (app/ai.php). Only public apps (no
 * secret; PKCE protects the sign-in) and only the return addresses in AI_REDIRECTS or on the
 * user's own computer.
 */
define('FINOTE_NO_SESSION', true);
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/ai.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    ai_json(405, ['error' => 'invalid_request', 'error_description' => 'Use POST.'], ['Allow: POST']);
}
$raw = (string) file_get_contents('php://input', false, null, 0, 20001);
$m = strlen($raw) <= 20000 ? json_decode($raw, true) : null;
if (!is_array($m) || array_is_list($m)) {
    ai_oauth_error(400, 'invalid_client_metadata', 'Send the client metadata as a JSON object.');
}
$uris = $m['redirect_uris'] ?? null;
if (!is_array($uris) || !$uris || !array_is_list($uris) || count($uris) > 5) {
    ai_oauth_error(400, 'invalid_redirect_uri', 'Give one to five redirect_uris.');
}
foreach ($uris as $u) {
    if (!is_string($u) || !ai_redirect_allowed($u)) {
        ai_oauth_error(400, 'invalid_redirect_uri', 'Finote sends people back only to Claude (' . AI_REDIRECTS[0]
            . ') or to an app on their own computer (http://localhost or http://127.0.0.1).');
    }
}
$uris = array_values(array_unique($uris));
$name = ai_clean_name(is_string($m['client_name'] ?? null) ? $m['client_name'] : '');
// Whatever else the app asked for, this is what it gets (RFC 7591 lets the server decide).
ai_json(201, [
    'client_id'                  => ai_client_id($name, $uris),
    'client_id_issued_at'        => time(),
    'client_name'                => $name,
    'redirect_uris'              => $uris,
    'grant_types'                => ['authorization_code', 'refresh_token'],
    'response_types'             => ['code'],
    'token_endpoint_auth_method' => 'none',
    'scope'                      => AI_SCOPE,
]);
