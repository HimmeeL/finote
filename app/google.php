<?php
/**
 * "Sign in with Google": OpenID Connect, authorization code flow with PKCE. No extra libraries.
 *
 * 1. google_start(): a random state, nonce and PKCE verifier are kept in the session, and the
 *    browser goes to Google's sign-in page.
 * 2. Google sends the browser back to auth/google.php with a one-time code. google_finish() checks
 *    the state, then swaps the code for an ID token directly with Google (server to server, over
 *    HTTPS, with the client secret and the PKCE verifier, so the token comes from Google itself),
 *    and checks its issuer, audience, expiry and nonce, and that Google verified the email address.
 *
 * Accounts: a Google account is known by its "sub" (an ID that never changes) and is connected to at
 * most one Finote account (table google_accounts).
 * - A connected Google account: signed in.
 * - An email Finote doesn't know: a new Finote account, without a password (one can be set later).
 * - An email that already has a Finote account: NOT signed in by Google alone. The owner signs in
 *   with the password once and Google is then connected. Finote doesn't check emails at sign-up, so
 *   someone could have made an account with another person's address earlier; this way that
 *   account can't catch the real owner (who would otherwise type their money data into it).
 * - Connecting one in Settings: the Google account with the same email right away, one with another email
 *   only with the password. From then on it signs in here, and a check with it counts like the password
 *   (is_you()), so nobody may add theirs on a laptop that was left open.
 *
 * Settings: GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET (README: Sign in with Google). Without them
 * no Google button is shown.
 */

require_once __DIR__ . '/http.php';

const GOOGLE_FLOW_TTL = 600;    // seconds to finish on Google's page
const GOOGLE_LINK_TTL = 1800;   // seconds to sign in with the password after Google found an existing account
const GOOGLE_FRESH    = 600;    // a Google check counts as recent for 10 minutes (Settings: instead of the password)

/** The four-colour Google "G", unchanged (Google's branding guidelines). */
const GOOGLE_G_SVG = '<svg viewBox="0 0 48 48" width="18" height="18" focusable="false" aria-hidden="true">'
    . '<path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/>'
    . '<path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/>'
    . '<path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/>'
    . '<path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/></svg>';

/** True when Sign in with Google is set up. */
function google_ready(): bool
{
    $g = (array) config('google', []);
    return preg_match('/^[A-Za-z0-9_.-]+\.apps\.googleusercontent\.com$/', (string) ($g['client_id'] ?? '')) === 1
        && strlen((string) ($g['client_secret'] ?? '')) >= 10;
}

function google_url(string $which): string
{
    $test = google_test_server();   // Finote's own test suite only (see bootstrap)
    if ($which === 'auth') {
        return ($test !== '' ? $test : 'https://accounts.google.com') . '/o/oauth2/v2/auth';
    }
    return $test !== '' ? $test . '/token' : 'https://oauth2.googleapis.com/token';
}

/** Where Google sends the browser back to. Google Cloud must list this exact address. */
function google_redirect_uri(): ?string
{
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if (!preg_match('/^[a-z0-9.-]+(:\d{1,5})?$/', $host)) {
        return null;
    }
    return (is_https() ? 'https' : 'http') . '://' . $host . url('auth/google.php');
}

/**
 * Off to Google's sign-in page. $mode: 'login' (Sign in page), 'signup' (Create account page) or
 * 'settings' (signed in: connect Google, or confirm it's you with the connected Google account);
 * $tab and $card say where in Settings to come back to.
 */
function google_start(string $mode, bool $remember = false, string $tab = 'security', string $card = ''): never
{
    $redirectUri = google_redirect_uri();
    if (!google_ready() || $redirectUri === null) {
        google_back(['mode' => $mode, 'tab' => $tab, 'card' => $card], 'error', t('Sign in with Google isn\'t available right now.'));
    }
    $state = bin2hex(random_bytes(16));
    $verifier = b64url(random_bytes(48));
    // A few at once, so two tabs (or a double click) still work; each one can be finished once.
    $flows = array_slice((array) ($_SESSION['google_flows'] ?? []), -2, null, true);
    $flows[$state] = ['nonce' => bin2hex(random_bytes(16)), 'verifier' => $verifier, 'mode' => $mode,
        'remember' => $remember, 'uid' => uid(), 'tab' => $tab, 'card' => $card, 'redirect' => $redirectUri, 'at' => time()];
    $_SESSION['google_flows'] = $flows;
    $query = [
        'client_id'             => config('google')['client_id'],
        'redirect_uri'          => $redirectUri,
        'response_type'         => 'code',
        'scope'                 => 'openid email profile',
        'state'                 => $state,
        'nonce'                 => $flows[$state]['nonce'],
        'code_challenge'        => b64url(hash('sha256', $verifier, true)),
        'code_challenge_method' => 'S256',
        'prompt'                => 'select_account',
    ];
    if ($mode === 'settings' && ($link = google_link_of(uid()))) {
        $query['login_hint'] = $link['email'];   // the connected Google account comes first
    }
    redirect(google_url('auth') . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
}

/** Google sent the browser back (auth/google.php). Always ends with a redirect. */
function google_finish(): never
{
    $state = (string) ($_GET['state'] ?? '');
    $flows = (array) ($_SESSION['google_flows'] ?? []);
    $flow = $state !== '' && is_array($flows[$state] ?? null) ? $flows[$state] : null;
    unset($_SESSION['google_flows'][$state]);   // used up, whatever happens next
    if ($flow === null || time() - (int) $flow['at'] > GOOGLE_FLOW_TTL) {
        google_back($flow ?? ['mode' => uid() ? 'settings' : 'login'], 'error', t('That Google sign-in expired. Please try again.'));
    }
    if (isset($_GET['error'])) {
        $cancelled = $_GET['error'] === 'access_denied';
        google_back($flow, $cancelled ? 'info' : 'error', t($cancelled ? 'Google sign-in was cancelled.' : 'Google sign-in didn\'t work. Please try again.'));
    }
    $code = (string) ($_GET['code'] ?? '');
    $id = $code !== '' && strlen($code) <= 2048 ? google_identity($code, $flow) : null;
    if ($id === null) {
        google_back($flow, 'error', t('Google sign-in didn\'t work. Please try again.'));
    }
    if ($flow['mode'] === 'settings') {
        google_finish_settings($flow, $id);
    }
    google_finish_login($flow, $id);
}

/** Swap the code for the ID token and check it. Returns [sub, email, name], or null. */
function google_identity(string $code, array $flow): ?array
{
    $g = (array) config('google', []);
    [$status, $body] = http_post(google_url('token'), http_build_query([
        'code'          => $code,
        'client_id'     => $g['client_id'],
        'client_secret' => $g['client_secret'],
        'redirect_uri'  => $flow['redirect'],
        'grant_type'    => 'authorization_code',
        'code_verifier' => $flow['verifier'],
    ], '', '&'), 'application/x-www-form-urlencoded');
    $res = json_decode($body, true);
    $parts = is_array($res) && is_string($res['id_token'] ?? null) ? explode('.', $res['id_token']) : [];
    $c = count($parts) === 3 ? json_decode(b64url_decode($parts[1]), true) : null;
    if ($status !== 200 || !is_array($c)) {
        $why = is_array($res) && is_string($res['error'] ?? null) ? $res['error'] : 'no ID token';
        error_log('Finote Google: sign-in failed (HTTP ' . $status . ': ' . mb_substr($why, 0, 80) . ')');
        return null;
    }
    $now = time();
    $aud = $c['aud'] ?? null;
    $why = match (true) {
        !in_array($c['iss'] ?? null, ['https://accounts.google.com', 'accounts.google.com'], true) => 'issuer',
        !($aud === $g['client_id'] || (is_array($aud) && in_array($g['client_id'], $aud, true) && ($c['azp'] ?? null) === $g['client_id'])) => 'audience',
        !is_int($c['exp'] ?? null) || $c['exp'] < $now - 300 => 'expired',
        !is_int($c['iat'] ?? null) || $c['iat'] > $now + 300 => 'issued later than now',
        !is_string($c['nonce'] ?? null) || !hash_equals((string) $flow['nonce'], $c['nonce']) => 'nonce',
        !is_string($c['sub'] ?? null) || !preg_match('/^[\x21-\x7e]{1,255}$/', $c['sub']) => 'subject',
        !in_array($c['email_verified'] ?? null, [true, 'true'], true) => 'email not verified by Google',
        !is_string($c['email'] ?? null) || !filter_var($c['email'], FILTER_VALIDATE_EMAIL) || strlen($c['email']) > 150 => 'email',
        default => null,
    };
    if ($why !== null) {
        error_log('Finote Google: ID token refused (' . $why . ')');
        return null;
    }
    $email = mb_strtolower($c['email']);
    $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($c['name'] ?? $c['given_name'] ?? '')));
    return ['sub' => $c['sub'], 'email' => $email, 'name' => mb_substr($name !== '' ? $name : strstr($email, '@', true), 0, 100)];
}

/** Sign in / Create account pages. */
function google_finish_login(array $flow, array $id): never
{
    $linked = auto_q('google_accounts', 'SELECT g.id AS link_id, u.id, u.fullname FROM google_accounts g JOIN users u ON u.id = g.user_id WHERE g.google_sub = ?',
        [$id['sub']])->fetch();
    if ($linked) {
        q('UPDATE google_accounts SET email = ?, last_login_at = ? WHERE id = ?', [$id['email'], now_dt(), $linked['link_id']]);
        google_sign_in((int) $linked['id'], (bool) $flow['remember']);
        flash('success', t('Welcome back, {name}.', ['name' => explode(' ', (string) $linked['fullname'])[0]]));
        redirect_after_login();
    }
    $user = row('SELECT id FROM users WHERE email = ?', [$id['email']]);
    if ($user) {
        if (scalar('SELECT COUNT(*) FROM google_accounts WHERE user_id = ?', [$user['id']])) {
            google_back($flow, 'error', t('The Finote account for this email is connected to a different Google account. Use that one, or your password.'));
        }
        // Not connected yet: the owner signs in with the password once (see the top of this file).
        unset($_SESSION['google_flows']);
        $_SESSION['google_link'] = ['sub' => $id['sub'], 'email' => $id['email'], 'at' => time()];
        redirect('auth/login.php');
    }
    // A new Finote account. Counts toward the same per-network limit as the sign-up form.
    $ip = client_ip();
    if ((int) scalar("SELECT COUNT(*) FROM login_attempts WHERE email = '#signup' AND ip = ? AND attempted_at > ?", [$ip, date('Y-m-d H:i:s', time() - 3600)]) >= 50) {
        google_back($flow, 'error', t('Too many sign-ups from this network. Try again in an hour.'));
    }
    q("INSERT INTO login_attempts (email, ip, attempted_at) VALUES ('#signup', ?, ?)", [$ip, now_dt()]);
    q("DELETE FROM login_attempts WHERE email = '#signup' AND attempted_at < ?", [date('Y-m-d H:i:s', time() - 86400)]);
    try {
        $uid = db_transaction(function () use ($id): int {
            // No password yet: a marker that never matches one (has_password() is false).
            $uid = insert_id('INSERT INTO users (fullname, email, password) VALUES (?, ?, ?)', [$id['name'], $id['email'], '!google-' . bin2hex(random_bytes(16))]);
            seed_user_defaults($uid);
            q('INSERT INTO google_accounts (user_id, google_sub, email, created_at, last_login_at) VALUES (?, ?, ?, ?, ?)',
                [$uid, $id['sub'], $id['email'], now_dt(), now_dt()]);
            return $uid;
        });
    } catch (PDOException $e) {   // the same Google account finishing twice at once: the other one won
        error_log('Finote Google: new account not made: ' . $e->getMessage());
        google_back($flow, 'error', t('Google sign-in didn\'t work. Please try again.'));
    }
    google_sign_in($uid, (bool) $flow['remember']);
    flash('success', t('Welcome to Finote, {name}! Your Cash account and categories are ready.', ['name' => explode(' ', $id['name'])[0]]));
    redirect_after_login();
}

/** Settings (signed in): connect Google, or confirm it's you with the connected Google account. */
function google_finish_settings(array $flow, array $id): never
{
    $uid = uid();
    if ($uid === 0 || $uid !== (int) $flow['uid']) {
        google_back(['mode' => 'login'], 'error', t('Sign in first, then try again.'));
    }
    $mine = google_link_of($uid);
    if ($mine) {
        if (!hash_equals((string) $mine['google_sub'], $id['sub'])) {
            google_back($flow, 'error', t('Use the Google account connected to Finote ({email}).', ['email' => $mine['email']]));
        }
        q('UPDATE google_accounts SET email = ?, last_login_at = ? WHERE user_id = ?', [$id['email'], now_dt(), $uid]);
        $_SESSION['google_ok'] = ['uid' => $uid, 'at' => time()];
        google_back($flow, 'success', t('Confirmed with Google. You can go ahead now.'));
    }
    if (auto_q('google_accounts', 'SELECT COUNT(*) FROM google_accounts WHERE google_sub = ?', [$id['sub']])->fetchColumn()) {
        google_back($flow, 'error', t('That Google account is already connected to another Finote account.'));
    }
    $me = row('SELECT email, password FROM users WHERE id = ?', [$uid]);
    if (has_password((string) $me['password']) && !hash_equals(mb_strtolower((string) $me['email']), $id['email'])) {
        // Another email than this account's: it waits for the password (see the top of this file).
        $_SESSION['google_link'] = ['sub' => $id['sub'], 'email' => $id['email'], 'at' => time(), 'uid' => $uid];
        google_back(['card' => ''] + $flow, 'info', t('Type your Finote password once to connect {email}.', ['email' => $id['email']]));
    }
    if (!google_connect($uid, $id)) {
        google_back($flow, 'error', t('Google couldn\'t be connected. Please try again.'));
    }
    $_SESSION['google_ok'] = ['uid' => $uid, 'at' => time()];
    google_back($flow, 'success', t('Google is connected. Next time you can sign in with Google.'));
}

/** Connects a Google account ([sub, email], checked by google_identity()). False: one of the two already has a connection, or it didn't work. */
function google_connect(int $userId, array $id): bool
{
    try {
        if (auto_q('google_accounts', 'SELECT COUNT(*) FROM google_accounts WHERE google_sub = ? OR user_id = ?', [$id['sub'], $userId])->fetchColumn()) {
            return false;
        }
        q('INSERT INTO google_accounts (user_id, google_sub, email, created_at, last_login_at) VALUES (?, ?, ?, ?, ?)',
            [$userId, $id['sub'], $id['email'], now_dt(), now_dt()]);
        return true;
    } catch (PDOException $e) {
        error_log('Finote Google: not connected: ' . $e->getMessage());
        return false;
    }
}

function google_sign_in(int $userId, bool $remember): void
{
    unset($_SESSION['google_link'], $_SESSION['google_flows']);
    login_user(['id' => $userId], $remember);
    $_SESSION['google_ok'] = ['uid' => $userId, 'at' => time()];   // a fresh Google check (Settings)
}

/** Back to the page the Google button was on, with a message. */
function google_back(array $flow, string $type, string $message): never
{
    flash($type, $message);
    $mode = (string) ($flow['mode'] ?? 'login');
    if ($mode === 'settings') {
        $tab = in_array($flow['tab'] ?? '', ['profile', 'security', 'hyperliquid'], true) ? $flow['tab'] : 'security';
        $card = in_array($flow['card'] ?? '', ['set-password', 'clear-data', 'delete-account'], true) ? '#' . $flow['card'] : '';
        redirect('pages/profile.php?tab=' . $tab . $card);
    }
    redirect($mode === 'signup' ? 'auth/signup.php' : 'auth/login.php');
}

/** The Google account connected to a Finote account: [google_sub, email], or null. */
function google_link_of(int $userId): ?array
{
    if ($userId <= 0) {
        return null;
    }
    try {
        return row('SELECT google_sub, email FROM google_accounts WHERE user_id = ?', [$userId]);
    } catch (PDOException $e) {
        if (missing_table($e)) {
            return null;   // nobody has used Google yet
        }
        throw $e;
    }
}

/** True when this session checked with the connected Google account in the last 10 minutes. */
function google_recent(): bool
{
    $ok = $_SESSION['google_ok'] ?? null;
    return is_array($ok) && (int) ($ok['uid'] ?? 0) === uid() && uid() > 0 && time() - (int) ($ok['at'] ?? 0) <= GOOGLE_FRESH;
}

/**
 * Is it really you? Asked before something that can't be undone or that changes how you sign in. Two answers count:
 * the password typed into the form, or a Google check a moment ago. So whoever always signs in with Google, and
 * forgot the password or never had one, can still clear the data, delete the account or choose a new password.
 */
function is_you(int $uid, mixed $typed): bool
{
    return google_recent() || (is_string($typed) && password_verify($typed, (string) scalar('SELECT password FROM users WHERE id = ?', [$uid])));
}

/**
 * A Google account that waits for a password: [sub, email, at], or null. Without $uid the one from the sign-in page
 * (its email already has a Finote account), with $uid the one this signed-in person wants to connect in Settings.
 */
function google_pending(int $uid = 0): ?array
{
    $p = $_SESSION['google_link'] ?? null;
    if (is_array($p) && (int) ($p['uid'] ?? 0) === $uid && time() - (int) ($p['at'] ?? 0) <= GOOGLE_LINK_TTL) {
        return $p;
    }
    unset($_SESSION['google_link']);
    return null;
}

/** After a password sign-in: connect the Google account that was waiting for it (same email only). */
function google_link_pending(int $userId, string $email): void
{
    $p = google_pending();
    unset($_SESSION['google_link']);
    if ($p !== null && hash_equals((string) $p['email'], $email) && google_connect($userId, $p)) {
        flash('success', t('Google is connected. Next time you can sign in with Google.'));
    }
}

/**
 * The Google button. It submits the form it sits in (Sign in, Create account), or with $form the
 * form with that id (Settings). $block: as wide as the form. $card: the card in Settings to come back to.
 */
function google_button(?string $label = null, string $form = '', bool $block = true, string $card = '1'): string
{
    $label ??= t('Continue with Google');
    return '<button type="submit" class="btn-google' . ($block ? '' : ' btn-google--inline') . '" name="google" value="' . e($card) . '" formnovalidate'
        . ($form !== '' ? ' form="' . e($form) . '"' : '') . '>'
        . '<span class="btn-google__g">' . GOOGLE_G_SVG . '</span><span>' . e($label) . '</span></button>';
}
