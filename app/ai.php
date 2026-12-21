<?php
/**
 * Finote for AI apps: signing in (OAuth 2.1 with PKCE, as the MCP authorization spec asks).
 *
 * An AI app such as Claude connects to https://<this site>/mcp (mcp.php, app/mcp.php). Without a
 * token it gets "401", reads the documents below, sends the user to Finote's "Allow access" page,
 * and then gets a token that works for that user's Finote only:
 *
 *   /.well-known/oauth-protected-resource   what /mcp is and where to sign in for it (RFC 9728)
 *   /.well-known/oauth-authorization-server the sign-in addresses (RFC 8414)
 *   oauth/register.php   an app introduces itself (RFC 7591). Nothing is stored: its client_id
 *                        carries its name and return addresses, and they are checked on every use.
 *   oauth/authorize.php  the "Allow access" page
 *   oauth/token.php      one-time code -> tokens; refresh token -> new tokens (each works once)
 *
 * Tokens are random; the database keeps only their SHA-256 (table ai_grants, one row per app the
 * user allowed). Settings -> AI lists the connected apps and disconnects them. Changing or
 * resetting the password disconnects them all (ai_forget_all() in app/bootstrap.php).
 */

const AI_SCOPE = 'finote';
const AI_ACCESS_TTL = 30 * 86400;   // an access token works 30 days, then the app gets a new one with its refresh token
const AI_IDLE_DAYS = 400;           // a connection not used for this long ends
const AI_CODE_TTL = 300;            // the one-time code from the Allow page: 5 minutes
const AI_MAX_GRANTS = 20;           // connected apps per account (the longest unused go first)
const AI_CALLS_PER_WINDOW = 200;    // tool calls per app per 10 minutes
// Where an app may send the user back to after "Allow": Claude on the web, desktop and phone
// (claude.com is the address Anthropic may move to). Apps on the user's own computer, such as
// Claude Code, use http://localhost or http://127.0.0.1 on any port (ai_is_loopback()).
const AI_REDIRECTS = ['https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback'];

/** https://this-site (no path), or '' when the request's host name looks wrong. */
function ai_origin(): string
{
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if (!preg_match('/^[a-z0-9.-]+(:\d{1,5})?$/', $host)) {
        return '';
    }
    return (is_https() ? 'https' : 'http') . '://' . $host;
}

/** The address AI apps connect to: what the user pastes into Claude. */
function ai_mcp_url(): string
{
    return ai_origin() . url('mcp');
}

/**
 * The address Settings -> AI tells the user to paste. The desktop app (Finote.exe) runs on this
 * computer, where Claude can't reach it; with DB_DRIVER=pgsql it shares the website's database,
 * so it shows the website's address (APP_URL) instead. Otherwise: this copy's own address.
 */
function ai_connect_url(): string
{
    $here = ai_mcp_url();
    $site = rtrim((string) config('app_url'), '/');
    if (ai_is_loopback($here) && config('db_driver') === 'pgsql' && preg_match('#^https://[a-z0-9.-]+$#i', $site) === 1) {
        return $site . '/mcp';
    }
    return $here;
}

/** The sign-in side's name ("issuer"): this site. */
function ai_issuer(): string
{
    return ai_origin() . rtrim(base_url(), '/');
}

/** A token's "resource" (RFC 8707): the /mcp address, with or without a final slash. */
function ai_resource_ok(string $resource): bool
{
    return $resource === ai_mcp_url() || $resource === ai_mcp_url() . '/';
}

// ---------------------------------------------------------------------------
// Apps and their return addresses
// ---------------------------------------------------------------------------

/** An address of an app on this computer: http://localhost[:port]/... or http://127.0.0.1[:port]/... */
function ai_is_loopback(string $uri): bool
{
    $p = parse_url($uri);
    return is_array($p) && ($p['scheme'] ?? '') === 'http' && in_array($p['host'] ?? '', ['localhost', '127.0.0.1'], true)
        && !isset($p['user']) && !isset($p['pass']) && !isset($p['fragment']);
}

/** A return address an app may register: one of AI_REDIRECTS, or an address on this computer. */
function ai_redirect_allowed(string $uri): bool
{
    if (strlen($uri) > 255 || preg_match('/[\x00-\x20\x7f"<>\\\\^`{|}]/', $uri)) {
        return false;
    }
    return in_array($uri, AI_REDIRECTS, true) || ai_is_loopback($uri);
}

/** Does the address the app asked for match the one it registered? Exactly; on this computer the port may differ (RFC 8252 7.3). */
function ai_redirect_matches(string $registered, string $given): bool
{
    if ($registered === $given) {
        return true;
    }
    if (!ai_is_loopback($registered) || !ai_is_loopback($given)) {
        return false;
    }
    $noPort = static fn (string $u): string => (string) preg_replace('#^(http://(?:localhost|127\.0\.0\.1))(?::\d+)?#', '$1', $u);
    return $noPort($registered) === $noPort($given);
}

/** What the "Allow access" page and Settings show for a return address: ['host' => ..., 'local' => bool]. */
function ai_redirect_label(string $uri): array
{
    return ['host' => (string) parse_url($uri, PHP_URL_HOST) . (parse_url($uri, PHP_URL_PORT) ? ':' . parse_url($uri, PHP_URL_PORT) : ''),
            'local' => ai_is_loopback($uri)];
}

/** An app's name as shown: no control characters, at most 60 characters. */
function ai_clean_name(string $name): string
{
    $name = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $name));
    return mb_substr($name !== '' ? $name : 'AI app', 0, 60);
}

/** The client_id of an app that registered: its name and return addresses, readable again later. */
function ai_client_id(string $name, array $uris): string
{
    return 'fnc_' . b64url((string) json_encode(['n' => $name, 'r' => array_values($uris)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

/** The app behind a client_id, checked again: ['name', 'redirect_uris', 'key' (its SHA-256)], or null. */
function ai_client(string $clientId): ?array
{
    if (strlen($clientId) > 2000 || !str_starts_with($clientId, 'fnc_')) {
        return null;
    }
    $d = json_decode(b64url_decode(substr($clientId, 4)), true);
    if (!is_array($d) || !is_string($d['n'] ?? null) || !is_array($d['r'] ?? null) || !$d['r'] || count($d['r']) > 5 || !array_is_list($d['r'])) {
        return null;
    }
    foreach ($d['r'] as $u) {
        if (!is_string($u) || !ai_redirect_allowed($u)) {
            return null;
        }
    }
    return ['name' => ai_clean_name($d['n']), 'redirect_uris' => $d['r'], 'key' => hash('sha256', $clientId)];
}

// ---------------------------------------------------------------------------
// Tokens and connections (table ai_grants)
// ---------------------------------------------------------------------------

function ai_new_token(string $prefix): string
{
    return $prefix . b64url(random_bytes(32));
}

function ai_hash(string $token): string
{
    return hash('sha256', $token);
}

/** The request's Authorization header ('' when none). Apache may pass it on under another name. */
function ai_auth_header(): string
{
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($h === '' && function_exists('getallheaders')) {
        foreach ((array) getallheaders() as $k => $v) {
            if (strcasecmp((string) $k, 'Authorization') === 0) {
                $h = $v;
                break;
            }
        }
    }
    return is_string($h) ? trim($h) : '';
}

/** The Bearer token the request carries, or ''. */
function ai_bearer(): string
{
    return preg_match('/^Bearer\s+([A-Za-z0-9._~+\/-]{1,200}=*)$/i', ai_auth_header(), $m) ? $m[1] : '';
}

/** One ai_grants row, or null. Also null before the table exists (no app was ever allowed). */
function ai_row(string $sql, array $params): ?array
{
    try {
        $r = q($sql, $params)->fetch();
        return $r ?: null;
    } catch (PDOException $e) {
        if (missing_table($e)) {
            return null;
        }
        throw $e;
    }
}

/** A change to ai_grants; returns the rows changed (0 before the table exists). */
function ai_exec(string $sql, array $params): int
{
    try {
        return q($sql, $params)->rowCount();
    } catch (PDOException $e) {
        if (missing_table($e)) {
            return 0;
        }
        throw $e;
    }
}

/** The connection a Bearer token belongs to, while its access token is good; else null. */
function ai_grant_for_token(string $token): ?array
{
    if ($token === '') {
        return null;
    }
    $g = ai_row('SELECT * FROM ai_grants WHERE access_hash = ?', [ai_hash($token)]);
    if (!$g || strtotime((string) $g['access_expires_at']) <= time() || !ai_resource_ok((string) $g['resource'])) {
        return null;
    }
    return $g;
}

/** "Allow" was pressed: a new connection that waits for its one-time code. Returns the code. */
function ai_grant_create(int $uid, array $req): string
{
    $code = ai_new_token('fnac_');
    auto_q('ai_grants', 'INSERT INTO ai_grants (user_id, client_key, client_name, redirect_uri, resource, code_hash, code_challenge, code_expires_at, created_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$uid, $req['client_key'], $req['client_name'], $req['redirect_uri'], $req['resource'], ai_hash($code), $req['code_challenge'],
         date('Y-m-d H:i:s', time() + AI_CODE_TTL), now_dt()]);
    ai_cleanup($uid);
    return $code;
}

/** Tidy up: codes never used, connections unused for AI_IDLE_DAYS, more than AI_MAX_GRANTS per account. */
function ai_cleanup(int $uid): void
{
    ai_exec('DELETE FROM ai_grants WHERE connected_at IS NULL AND code_expires_at < ?', [now_dt()]);
    ai_exec('DELETE FROM ai_grants WHERE COALESCE(last_used_at, created_at) < ?', [date('Y-m-d H:i:s', time() - AI_IDLE_DAYS * 86400)]);
    $ids = array_map('intval', array_column(q('SELECT id FROM ai_grants WHERE user_id = ? ORDER BY COALESCE(last_used_at, created_at) DESC, id DESC', [$uid])->fetchAll(), 'id'));
    foreach (array_slice($ids, AI_MAX_GRANTS) as $id) {
        ai_exec('DELETE FROM ai_grants WHERE id = ?', [$id]);
    }
}

/** The AI apps connected to an account, last used first. */
function ai_connections(int $uid): array
{
    try {
        return q('SELECT id, client_name, redirect_uri, connected_at, last_used_at FROM ai_grants
                   WHERE user_id = ? AND connected_at IS NOT NULL ORDER BY COALESCE(last_used_at, connected_at) DESC, id DESC', [$uid])->fetchAll();
    } catch (PDOException $e) {
        if (missing_table($e)) {
            return [];
        }
        throw $e;
    }
}

/** Settings -> AI -> Disconnect. True when there was such a connection. */
function ai_disconnect(int $uid, int $grantId): bool
{
    return $grantId > 0 && ai_exec('DELETE FROM ai_grants WHERE id = ? AND user_id = ?', [$grantId, $uid]) > 0;
}

/** The answer of the token endpoint (RFC 6749 5.1). */
function ai_token_response(string $access, string $refresh): array
{
    return ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => AI_ACCESS_TTL, 'refresh_token' => $refresh, 'scope' => AI_SCOPE];
}

// ---------------------------------------------------------------------------
// Discovery documents
// ---------------------------------------------------------------------------

/** RFC 9728: what /mcp is and where to sign in for it. */
function ai_resource_metadata(bool $slash = false): array
{
    return [
        'resource'                 => ai_mcp_url() . ($slash ? '/' : ''),
        'authorization_servers'    => [ai_issuer()],
        'scopes_supported'         => [AI_SCOPE],
        'bearer_methods_supported' => ['header'],
        'resource_name'            => 'Finote',
    ];
}

/** RFC 8414: the sign-in addresses and what they support. */
function ai_server_metadata(): array
{
    $o = ai_origin();
    return [
        'issuer'                                         => ai_issuer(),
        'authorization_endpoint'                         => $o . url('oauth/authorize.php'),
        'token_endpoint'                                 => $o . url('oauth/token.php'),
        'registration_endpoint'                          => $o . url('oauth/register.php'),
        'scopes_supported'                               => [AI_SCOPE],
        'response_types_supported'                       => ['code'],
        'response_modes_supported'                       => ['query'],
        'grant_types_supported'                          => ['authorization_code', 'refresh_token'],
        'token_endpoint_auth_methods_supported'          => ['none'],
        'code_challenge_methods_supported'               => ['S256'],
        'authorization_response_iss_parameter_supported' => true,
        'service_documentation'                          => $o . url('pages/profile.php', ['tab' => 'ai']),
    ];
}

// ---------------------------------------------------------------------------
// Answers
// ---------------------------------------------------------------------------

/** Send JSON and stop. Never cached: it may carry tokens. */
function ai_json(int $status, $data, array $headers = []): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    header('Pragma: no-cache');
    foreach ($headers as $h) {
        header($h);
    }
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** An OAuth error (RFC 6749 5.2). */
function ai_oauth_error(int $status, string $error, string $description): never
{
    ai_json($status, ['error' => $error, 'error_description' => $description]);
}

/** The request body as an array: JSON, or a form (application/x-www-form-urlencoded). */
function ai_request_params(): array
{
    if ($_POST) {
        return $_POST;
    }
    $raw = (string) file_get_contents('php://input', false, null, 0, 65537);
    if (strlen($raw) > 65536) {
        ai_oauth_error(413, 'invalid_request', 'The request is too large.');
    }
    $type = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    if (str_contains($type, 'json')) {
        $j = json_decode($raw, true);
        return is_array($j) && !array_is_list($j) ? $j : [];
    }
    parse_str($raw, $form);
    return $form;
}
