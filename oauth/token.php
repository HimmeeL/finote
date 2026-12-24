<?php
/**
 * Tokens for AI apps (OAuth 2.1 token endpoint, see app/ai.php).
 *   grant_type=authorization_code: the one-time code from "Allow access" + the PKCE verifier
 *   grant_type=refresh_token:      new tokens; the refresh token used stops working (rotation)
 * Public apps only: the app sends its client_id, no secret.
 */
define('FINOTE_NO_SESSION', true);
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/ai.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    ai_json(405, ['error' => 'invalid_request', 'error_description' => 'Use POST.'], ['Allow: POST']);
}
if (ai_origin() === '') {
    ai_oauth_error(400, 'invalid_request', 'Unknown host name.');
}
$p = ai_request_params();
$s = static fn (string $k): string => is_string($p[$k] ?? null) ? $p[$k] : '';

// Which app asks: its client_id in the body, or as the user name of HTTP Basic (without a password).
$clientId = $s('client_id');
if ($clientId === '' && preg_match('/^Basic\s+([A-Za-z0-9+\/=]+)$/i', ai_auth_header(), $m)) {
    $pair = (string) base64_decode($m[1], true);
    $clientId = rawurldecode(explode(':', $pair, 2)[0]);
}
$client = ai_client($clientId);
if (!$client) {
    ai_oauth_error(401, 'invalid_client', 'Unknown client. Register again.');   // Claude then registers again
}
$resource = $s('resource');
if ($resource !== '' && !ai_resource_ok($resource)) {
    ai_oauth_error(400, 'invalid_target', 'Tokens are only for ' . ai_mcp_url() . '.');
}
$now = now_dt();
$accessUntil = date('Y-m-d H:i:s', time() + AI_ACCESS_TTL);

if ($s('grant_type') === 'authorization_code') {
    $code = $s('code');
    $g = $code !== '' && strlen($code) <= 200 ? ai_row('SELECT * FROM ai_grants WHERE code_hash = ?', [ai_hash($code)]) : null;
    if (!$g) {
        ai_oauth_error(400, 'invalid_grant', 'The code is not valid.');
    }
    if ($g['connected_at'] !== null) {
        // A code works once. Used again, someone else may have it: the connection it made ends too.
        ai_exec('DELETE FROM ai_grants WHERE id = ?', [$g['id']]);
        ai_oauth_error(400, 'invalid_grant', 'The code was already used.');
    }
    if (strtotime((string) $g['code_expires_at']) < time()) {
        ai_exec('DELETE FROM ai_grants WHERE id = ?', [$g['id']]);
        ai_oauth_error(400, 'invalid_grant', 'The code has expired. Connect again.');
    }
    if (!hash_equals((string) $g['client_key'], $client['key'])) {
        ai_oauth_error(400, 'invalid_grant', 'The code was given to another client.');
    }
    $redirect = $s('redirect_uri');
    if ($redirect !== '' && $redirect !== $g['redirect_uri']) {
        ai_oauth_error(400, 'invalid_grant', 'redirect_uri does not match the one used to ask for the code.');
    }
    $verifier = $s('code_verifier');
    if (!preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier) || !hash_equals((string) $g['code_challenge'], b64url(hash('sha256', $verifier, true)))) {
        ai_oauth_error(400, 'invalid_grant', 'The code_verifier does not match (PKCE).');
    }
    $access = ai_new_token('fnat_');
    $refresh = ai_new_token('fnrt_');
    $done = ai_exec('UPDATE ai_grants SET connected_at = ?, code_challenge = NULL, access_hash = ?, access_expires_at = ?, access_used_at = NULL,
                            refresh_hash = ?, last_used_at = ? WHERE id = ? AND connected_at IS NULL',
        [$now, ai_hash($access), $accessUntil, ai_hash($refresh), $now, $g['id']]);
    if ($done !== 1) {
        ai_oauth_error(400, 'invalid_grant', 'The code was already used.');
    }
    mark_changed((int) $g['user_id']);   // Settings -> AI, open in another tab, shows it by itself (app/forms.php)
    ai_json(200, ai_token_response($access, $refresh));
}

if ($s('grant_type') === 'refresh_token') {
    $old = $s('refresh_token');
    $h = ai_hash($old);
    if ($old === '' || strlen($old) > 200) {
        ai_oauth_error(400, 'invalid_grant', 'The refresh token is not valid.');
    }
    $access = ai_new_token('fnat_');
    $refresh = ai_new_token('fnrt_');
    for ($try = 0; $try < 2; $try++) {
        $g = ai_row('SELECT * FROM ai_grants WHERE refresh_hash = ?', [$h]);
        $where = 'refresh_hash = ?';
        if (!$g) {
            // The refresh token before the newest one. The app may never have received the newest
            // (a slow server wake-up can cut the answer off), so it works again, but only while the
            // access token given with the newest one was never used. After that, someone else has it.
            $g = ai_row('SELECT * FROM ai_grants WHERE prev_refresh_hash = ?', [$h]);
            if (!$g) {
                ai_oauth_error(400, 'invalid_grant', 'The refresh token is not valid. Connect again.');
            }
            if ($g['access_used_at'] !== null) {
                ai_exec('DELETE FROM ai_grants WHERE id = ?', [$g['id']]);
                ai_oauth_error(400, 'invalid_grant', 'This refresh token was already used. Connect again.');
            }
            $where = 'prev_refresh_hash = ? AND access_used_at IS NULL';
        }
        if (!hash_equals((string) $g['client_key'], $client['key'])) {
            ai_oauth_error(400, 'invalid_grant', 'The refresh token belongs to another client.');
        }
        if (strtotime((string) ($g['last_used_at'] ?? $g['created_at'])) < time() - AI_IDLE_DAYS * 86400) {
            ai_exec('DELETE FROM ai_grants WHERE id = ?', [$g['id']]);
            ai_oauth_error(400, 'invalid_grant', 'This connection was not used for too long. Connect again.');
        }
        $done = ai_exec("UPDATE ai_grants SET access_hash = ?, access_expires_at = ?, access_used_at = NULL, refresh_hash = ?,
                                prev_refresh_hash = ?, last_used_at = ? WHERE id = ? AND $where",
            [ai_hash($access), $accessUntil, ai_hash($refresh), $h, $now, $g['id'], $h]);
        if ($done === 1) {
            ai_json(200, ai_token_response($access, $refresh));
        }
        // Another refresh with the same token got there first: look again.
    }
    ai_oauth_error(400, 'invalid_grant', 'The refresh token is not valid. Connect again.');
}

ai_oauth_error(400, 'unsupported_grant_type', 'Use authorization_code or refresh_token.');
