<?php
/**
 * "Allow access" page for an AI app (OAuth 2.1 authorization endpoint, PKCE S256 only; see app/ai.php).
 *
 * GET:  the app's request is checked. A bad app or return address gets an error page here (it is
 *       never sent anywhere); other problems go back to the app as an OAuth error. Not signed in:
 *       the visitor signs in first and comes back (redirect_after_login()). Then: who asks, what
 *       it may do, where the browser goes next, and Allow / Cancel.
 * POST: Allow makes a connection waiting for its one-time code and sends the browser back to the
 *       app with that code; Cancel sends back "access_denied".
 */
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/ai.php';

/** A page that explains what went wrong, for requests that can't safely go back to the app. */
function authorize_problem(string $text): never
{
    http_response_code(400);
    auth_start(t('Allow access'));
    ?>
        <div>
            <h1 class="auth__title"><?= te('This connection link isn\'t valid') ?></h1>
            <p class="auth__sub"><?= e($text) ?></p>
        </div>
        <a class="btn btn-secondary btn-lg btn-block" href="<?= url('pages/dashboard.php') ?>"><?= te('Back to Finote') ?></a>
    <?php
    auth_end();
    exit;
}

/** Back to the app: its return address with these values added (and "iss", RFC 9207). */
function authorize_back(string $redirectUri, array $values): never
{
    $values['iss'] = ai_issuer();
    $values = array_filter($values, static fn ($v) => $v !== null && $v !== '');
    redirect($redirectUri . (str_contains($redirectUri, '?') ? '&' : '?') . http_build_query($values));
}

if (ai_origin() === '') {
    authorize_problem(t('Start connecting again from your AI app.'));
}

// ---------------------------------------------------------------------------
// POST: Allow or Cancel
// ---------------------------------------------------------------------------
if (is_post()) {
    verify_csrf();
    $rid = (string) input('request');
    $req = $_SESSION['oauth_requests'][$rid] ?? null;
    unset($_SESSION['oauth_requests'][$rid]);
    $user = current_user();
    if (!is_array($req) || time() - (int) $req['at'] > 900 || !$user || (int) $user['id'] !== (int) $req['uid']) {
        authorize_problem(t('This request has expired. Start connecting again from your AI app.'));
    }
    if (input('decision') !== 'allow') {
        authorize_back($req['redirect_uri'], ['error' => 'access_denied', 'error_description' => 'The user did not allow access.', 'state' => $req['state']]);
    }
    $code = ai_grant_create((int) $user['id'], $req);
    authorize_back($req['redirect_uri'], ['code' => $code, 'state' => $req['state']]);
}

// ---------------------------------------------------------------------------
// GET: check the request
// ---------------------------------------------------------------------------
$g = static fn (string $k): string => is_string($_GET[$k] ?? null) ? $_GET[$k] : '';
$client = ai_client($g('client_id'));
if (!$client) {
    authorize_problem(t('Finote doesn\'t know this app. Start connecting again from your AI app.'));
}
$redirectUri = $g('redirect_uri');
if ($redirectUri === '' && count($client['redirect_uris']) === 1) {
    $redirectUri = $client['redirect_uris'][0];
}
$registered = false;
foreach ($client['redirect_uris'] as $u) {
    $registered = $registered || ai_redirect_matches($u, $redirectUri);
}
if (!$registered || !ai_redirect_allowed($redirectUri)) {
    authorize_problem(t('The app asked to go back to an address it didn\'t register. Start connecting again from your AI app.'));
}
$state = $g('state');
if (strlen($state) > 1000) {
    authorize_problem(t('Start connecting again from your AI app.'));
}
if ($g('response_type') !== 'code') {
    authorize_back($redirectUri, ['error' => 'unsupported_response_type', 'error_description' => 'Use response_type=code.', 'state' => $state]);
}
$challenge = $g('code_challenge');
if ($g('code_challenge_method') !== 'S256' || !preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $challenge)) {
    authorize_back($redirectUri, ['error' => 'invalid_request', 'error_description' => 'PKCE with code_challenge_method=S256 is required.', 'state' => $state]);
}
$resource = $g('resource') !== '' ? $g('resource') : ai_mcp_url();
if (!ai_resource_ok($resource)) {
    authorize_back($redirectUri, ['error' => 'invalid_target', 'error_description' => 'Finote only gives access to ' . ai_mcp_url() . '.', 'state' => $state]);
}

$user = current_user();
if (!$user) {
    // Sign in (or create an account) first, then back here.
    $_SESSION['after_login'] = ['path' => 'oauth/authorize.php?' . http_build_query(array_filter([
        'response_type' => 'code', 'client_id' => $g('client_id'), 'redirect_uri' => $redirectUri, 'state' => $state,
        'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'scope' => $g('scope'), 'resource' => $g('resource'),
    ], static fn ($v) => $v !== '')), 'at' => time()];
    flash('info', t('Sign in to connect {app} to Finote.', ['app' => $client['name']]));
    redirect('auth/login.php');
}

// The form below sends the browser on to the app: allow that address in this page's CSP.
$to = ai_redirect_label($redirectUri);
send_csp([(string) parse_url($redirectUri, PHP_URL_SCHEME) . '://' . $to['host']]);

$rid = bin2hex(random_bytes(12));
$pending = array_slice((array) ($_SESSION['oauth_requests'] ?? []), -4, null, true);   // a few tabs at once at most
$pending[$rid] = ['uid' => (int) $user['id'], 'client_key' => $client['key'], 'client_name' => $client['name'], 'redirect_uri' => $redirectUri,
                  'code_challenge' => $challenge, 'state' => $state, 'resource' => $resource, 'at' => time()];
$_SESSION['oauth_requests'] = $pending;

auth_start(t('Allow access'));
?>
        <div class="consent__head">
            <span class="consent__icon" aria-hidden="true"><?= icon('sparkles') ?></span>
            <h1 class="auth__title"><?= t('Allow {app} to use your Finote?', ['app' => '<span class="consent__app">' . e($client['name']) . '</span>']) ?></h1>
            <p class="auth__sub"><?= t('Signed in as {email}', ['email' => '<strong>' . e($user['email']) . '</strong>']) ?></p>
        </div>

        <div class="stack-sm">
            <p class="fw-700"><?= te('It will be able to:') ?></p>
            <ul class="consent__list">
                <li><?= icon('eye') ?><span><?= te('See your accounts, balances, transactions, budgets, savings goals and debts') ?></span></li>
                <li><?= icon('pencil') ?><span><?= te('Add, change and delete your income, expenses and transfers') ?></span></li>
            </ul>
        </div>

        <?php if ($to['local']): ?>
            <div class="callout callout--warning" role="note"><?= icon('alert-triangle') ?>
                <span><?= t('Next you go to {host}, an app on this computer. Allow it only if you just started connecting from an app such as Claude Code.', ['host' => '<strong>' . e($to['host']) . '</strong>']) ?></span></div>
        <?php else: ?>
            <div class="callout" role="note"><?= icon('external-link') ?>
                <span><?= t('Next you go back to {host}.', ['host' => '<strong>' . e($to['host']) . '</strong>']) ?></span></div>
        <?php endif; ?>

        <form method="post" class="consent__actions">
            <?= csrf_field() ?>
            <input type="hidden" name="request" value="<?= e($rid) ?>">
            <button type="submit" name="decision" value="deny" class="btn btn-secondary btn-lg"><?= te('Cancel') ?></button>
            <button type="submit" name="decision" value="allow" class="btn btn-primary btn-lg"><?= icon('check') ?> <?= te('Allow') ?></button>
        </form>
        <p class="auth__note"><?= te('You can disconnect it any time in Settings → AI.') ?></p>
<?php auth_end(); ?>
