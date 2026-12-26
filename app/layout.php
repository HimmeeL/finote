<?php
/**
 * Finote layout + small UI components.
 *
 * App page skeleton:
 *     $user = require_login();
 *     page_start('Transactions', 'transactions', ['subtitle' => 'Every rupiah in and out']);
 *     ... page HTML ...
 *     page_end(['charts' => true, 'scripts' => ['js/pages/transactions.js']]);
 *
 * Auth pages use auth_start()/auth_end(); the landing page has its own markup.
 */

declare(strict_types=1);

// CDN_FONTS, CDN_ICONS and CDN_CHARTS (with their integrity hashes) live in bootstrap.php,
// next to the Content-Security-Policy that allows exactly those files.

function nav_items(): array
{
    return [
        t('Overview') => [
            'dashboard'    => [t('Dashboard'), 'smart-home', 'pages/dashboard.php'],
            'transactions' => [t('Transactions'), 'arrows-exchange', 'pages/transactions.php'],
            'accounts'     => [t('Accounts'), 'wallet', 'pages/accounts.php'],
        ],
        t('Planning') => [
            'budgets' => [t('Budgets'), 'chart-donut', 'pages/budgets.php'],
            'savings' => [t('Savings goals'), 'pig-money', 'pages/savings.php'],
            'debts'   => [t('Debts'), 'file-invoice', 'pages/debts.php'],
        ],
        t('Insights') => [
            'reports' => [t('Reports'), 'chart-histogram', 'pages/reports.php'],
            'health'  => [t('Money health'), 'heart-rate-monitor', 'pages/health.php'],
        ],
    ];
}

/** The tip of the day in the sidebar: [title, text]. */
function money_tips(): array
{
    return [
        [t('Pay yourself first'), t('Move money to savings on payday, before you start spending.')],
        [t('Earn more, save more'), t('When your income grows, let your savings grow with it, not only your spending.')],
        [t('Emergency fund'), t('Aim for 3 to 6 months of spending kept somewhere easy to reach.')],
        [t('Small leaks add up'), t('Rp 25.000 coffee a day is about Rp 750.000 a month.')],
        [t('Wait 24 hours'), t('For anything you did not plan to buy, sleep on it first.')],
        [t('Review weekly'), t('Five minutes every Sunday keeps your notes accurate.')],
        [t('Name your goals'), t('A goal with a name and a date is much easier to save for.')],
    ];
}

/** opts: styles (extra css), theme ('light' | 'dark', app pages only) */
function html_head(string $title, array $opts = []): void
{
    $theme = ($opts['theme'] ?? 'light') === 'dark' ? 'dark' : 'light';
    ?>
<!doctype html>
<html lang="<?= lang() ?>" data-theme="<?= $theme ?>"<?= in_windows_app() ? ' data-app' : '' ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="<?= $theme === 'dark' ? '#0D1411' : '#DCEBE3' ?>">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <meta name="base-url" content="<?= e(base_url()) ?>">
    <?php if (!empty($opts['app'])): /* the last four are for assets/js/forms.js and live.js, see app/forms.php */ ?>
    <meta name="currencies" content="<?= attr_json(array_map(fn ($c) => [$c['min'], $c['max'], $c['input']], CURRENCIES)) ?>">
    <meta name="who" content="<?= who() ?>">
    <meta name="note-key" content="<?= e(note_key()) ?>">
    <meta name="seen" content="<?= e($GLOBALS['__finote_seen'] ?? '') ?>">
    <?php if (!empty($_SESSION['remember'])): ?><meta name="remembered" content="1"><?php endif; ?>
    <?php endif; ?>
    <title><?= e($title) ?> · Finote</title>
    <link rel="icon" href="<?= asset('images/favicon.svg') ?>" type="image/svg+xml">
    <link rel="apple-touch-icon" href="<?= asset('images/app/apple-touch-icon.png') ?>">
    <link rel="manifest" href="<?= url(lang() === 'id' ? 'manifest.id.webmanifest' : 'manifest.webmanifest') ?>">
    <meta name="apple-mobile-web-app-title" content="Finote">
    <style>@media (prefers-reduced-motion: no-preference) { @view-transition { navigation: auto; } }</style>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="<?= CDN_FONTS ?>">
    <?php if (!empty($opts['google_font'])): ?>
    <link rel="stylesheet" href="<?= CDN_FONT_GOOGLE_BUTTON ?>">
    <?php endif; ?>
    <link rel="stylesheet" href="<?= CDN_ICONS ?>" integrity="<?= CDN_ICONS_SRI ?>" crossorigin="anonymous">
    <link rel="stylesheet" href="<?= asset('css/app.css') ?>">
    <link rel="stylesheet" href="<?= asset('css/theme.css') ?>">
    <?php foreach ($opts['styles'] ?? [] as $css): ?>
    <link rel="stylesheet" href="<?= asset($css) ?>">
    <?php endforeach; ?>
</head>
    <?php
}

function brand_html(string $href, string $class = 'brand'): string
{
    return '<a class="' . e($class) . '" href="' . e($href) . '"><span class="brand__mark" aria-hidden="true"><i class="ti ti-notes"></i></span>'
        . '<span class="brand__name">Fi<b>note</b></span></a>';
}

/** Is the menu folded to its icons? A choice of this browser: cookie finote_menu, written by assets/js/app.js ("Folding the menu"). */
function menu_folded(): bool
{
    return ($_COOKIE['finote_menu'] ?? '') === 'folded';
}

/** Open an app page (sidebar + topbar). opts: subtitle, actions (raw HTML), styles, no_fab */
function page_start(string $title, string $active = '', array $opts = []): void
{
    $user = current_user();
    $GLOBALS['__finote_page_opts'] = $opts;
    $GLOBALS['__finote_active'] = $active;
    $overdue = $user ? (int) scalar("SELECT COUNT(*) FROM debts WHERE user_id = ? AND status = 'active' AND due_date < ?", [$user['id'], today()]) : 0;
    $tips = money_tips();
    $tip = $tips[(int) date('z') % count($tips)];
    $folded = menu_folded();
    if ($folded && !headers_sent()) {   // again a year from now (Safari forgets a cookie written by a script after a week)
        setcookie('finote_menu', 'folded', ['expires' => time() + 365 * 86400, 'path' => '/', 'secure' => is_https(), 'samesite' => 'Lax']);
    }
    html_head($title, $opts + ['theme' => $user['theme'] ?? 'light', 'app' => true]);
    ?>
<body class="app-body<?= $folded ? ' is-folded' : '' ?>">
<div class="app">
    <aside class="sidebar" id="sidebar" aria-label="<?= te('Main navigation') ?>">
        <div class="sidebar__head">
            <?= brand_html(url('pages/dashboard.php')) ?>
            <button type="button" class="sidebar__fold" data-fold="<?= attr_json([t('Collapse menu'), t('Expand menu')]) ?>" aria-controls="sidebar" aria-expanded="<?= $folded ? 'false' : 'true' ?>" aria-label="<?= $folded ? te('Expand menu') : te('Collapse menu') ?>"><i class="ti ti-layout-sidebar-left-<?= $folded ? 'expand' : 'collapse' ?>" aria-hidden="true"></i></button>
        </div>
        <nav class="nav">
            <?php foreach (nav_items() as $group => $items): ?>
                <span class="nav__label"><?= e($group) ?></span>
                <?php foreach ($items as $key => [$label, $icon, $href]): ?>
                    <a href="<?= url($href) ?>" class="nav__item<?= $key === $active ? ' is-active' : '' ?>"<?= $key === $active ? ' aria-current="page"' : '' ?>>
                        <i class="ti ti-<?= e($icon) ?>" aria-hidden="true"></i>
                        <span><?= e($label) ?></span>
                        <?php if ($key === 'debts' && $overdue > 0): ?><span class="nav__badge" title="<?= te('Overdue') ?>"><?= $overdue ?></span><?php endif; ?>
                    </a>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </nav>
        <div class="sidebar__tip">
            <strong><i class="ti ti-bulb"></i><?= e($tip[0]) ?></strong>
            <?= e($tip[1]) ?>
        </div>
        <div class="sidebar__foot">
            <a href="<?= url('pages/profile.php') ?>" class="nav__item<?= $active === 'profile' ? ' is-active' : '' ?>">
                <i class="ti ti-settings" aria-hidden="true"></i><span><?= te('Settings') ?></span>
            </a>
            <div class="user-card">
                <span class="avatar"><?= e(initials($user['fullname'] ?? 'U')) ?></span>
                <span class="user-card__text">
                    <strong><?= e($user['fullname'] ?? '') ?></strong>
                    <small><?= e($user['email'] ?? '') ?></small>
                </span>
                <form method="post" action="<?= url('auth/logout.php') ?>" data-confirm="<?= te('Sign out of Finote?') ?>" data-confirm-label="<?= te('Sign out') ?>" data-confirm-tone="primary">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-ghost btn-icon btn-sm" aria-label="<?= te('Sign out') ?>" title="<?= te('Sign out') ?>"><i class="ti ti-logout"></i></button>
                </form>
            </div>
        </div>
    </aside>
    <div class="sidebar-scrim" data-sidebar-close></div>

    <div class="main">
        <header class="topbar">
            <button type="button" class="btn btn-ghost btn-icon topbar__menu" data-sidebar-open aria-label="<?= te('Open menu') ?>"><i class="ti ti-menu-2"></i></button>
            <div class="topbar__title">
                <h1><?= e($title) ?></h1>
                <?php if (!empty($opts['subtitle'])): ?><p><?= e($opts['subtitle']) ?></p><?php endif; ?>
            </div>
            <div class="topbar__actions">
                <?= $opts['actions'] ?? '' ?>
                <span class="topbar__date"><i class="ti ti-calendar"></i><?= e(fmt_weekday_date(today())) ?></span>
            </div>
        </header>
        <main class="page" id="main">
    <?php
}

/** Close an app page. opts: charts (bool), scripts (asset paths), inline (raw JS). */
function page_end(array $opts = []): void
{
    $startOpts = $GLOBALS['__finote_page_opts'] ?? [];
    $uid = uid();
    ?>
        </main>
    </div>
</div>
    <?php if ($uid && empty($startOpts['no_fab'])): ?>
        <button type="button" class="fab" data-open="tx-modal" data-title="<?= te('New transaction') ?>" aria-label="<?= te('Add a transaction') ?>"><i class="ti ti-plus"></i><span><?= te('Add') ?></span></button>
    <?php endif; ?>
    <?php if ($uid) { echo tabbar_html((string) ($GLOBALS['__finote_active'] ?? '')); } ?>
    <?php if ($uid) { render_tx_modal($uid); } ?>
    <?php render_shared_overlays(); ?>
    <?php if (!empty($opts['charts'])): ?><script src="<?= CDN_CHARTS ?>" integrity="<?= CDN_CHARTS_SRI ?>" crossorigin="anonymous"></script><?php endif; ?>
<script src="<?= asset('js/app.js') ?>"></script>
<script src="<?= asset('js/pick.js') ?>"></script>
<script src="<?= asset('js/live.js') ?>"></script>
<script src="<?= asset('js/forms.js') ?>"></script>
<?php if (!empty($opts['charts'])): ?><script src="<?= asset('js/charts.js') ?>"></script><?php endif; ?>
<?php foreach ($opts['scripts'] ?? [] as $js): ?>
<script src="<?= asset($js) ?>"></script>
<?php endforeach; ?>
<?php if (!empty($opts['inline'])): ?><script nonce="<?= csp_nonce() ?>"><?= $opts['inline'] ?></script><?php endif; ?>
</body>
</html>
    <?php
}

/**
 * Phone tab bar (CSS shows it only on narrow screens, where it replaces the floating Add
 * button and the topbar menu button): three places, Add in the middle, and Menu, which
 * opens the drawer with every page. Menu is lit on pages that are not in the bar.
 */
function tabbar_html(string $active): string
{
    $item = static function (string $key, string $label, string $icon, string $href) use ($active): string {
        $on = $key === $active;
        return '<a class="tabbar__item' . ($on ? ' is-active' : '') . '" href="' . url($href) . '"' . ($on ? ' aria-current="page"' : '') . '>'
            . '<i class="ti ti-' . $icon . '" aria-hidden="true"></i><span>' . e($label) . '</span></a>';
    };
    $inBar = in_array($active, ['dashboard', 'transactions', 'budgets'], true);
    return '<nav class="tabbar" aria-label="' . te('Quick menu') . '">'
        . $item('dashboard', t('Home'), 'smart-home', 'pages/dashboard.php')
        . $item('transactions', t('Activity'), 'arrows-exchange', 'pages/transactions.php')
        . '<button type="button" class="tabbar__add" data-open="tx-modal" data-title="' . te('New transaction') . '" aria-label="' . te('Add a transaction') . '"><i class="ti ti-plus" aria-hidden="true"></i></button>'
        . $item('budgets', t('Budgets'), 'chart-donut', 'pages/budgets.php')
        . '<button type="button" class="tabbar__item' . ($inBar ? '' : ' is-active') . '" data-sidebar-open aria-label="' . te('Open menu') . '"><i class="ti ti-menu-2" aria-hidden="true"></i><span>' . te('Menu') . '</span></button>'
        . '</nav>';
}

/**
 * The one transaction form (expense / income / transfer), used by the floating
 * "Add" button on every page and by the edit buttons on the transactions page.
 * Posts to pages/transactions.php.
 */
function render_tx_modal(int $uid): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $changes = basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) === 'transactions.php';   // only there it also changes entries
    $accounts = accounts_with_balance($uid, $changes);
    $only = array_values(array_filter($accounts, static fn (array $a): bool => !$a['is_archived']));
    $only = count($only) === 1 ? $only[0]['id'] : null;
    $cats = categories_for($uid);
    // With accounts in other currencies the account comes first: it decides what the amount is in.
    $foreign = count(rupiah_accounts($accounts)) < count($accounts);

    $amountField = static function () use ($foreign): void { ?>
                <div class="field">
                    <label class="label" for="tx-amount"><?= te('Amount') ?></label>
                    <div class="input-money input-money--lg"><span>Rp</span><input class="input" id="tx-amount" type="text" inputmode="numeric" autocomplete="off" name="amount" placeholder="0" data-money required></div>
                    <div class="chips chips--amounts">
                        <?php foreach ([10000, 25000, 50000, 100000, 500000] as $q): ?>
                            <button type="button" class="chip" data-quick-amount="<?= $q ?>">+<?= e(str_replace('Rp' . NBSP, '', money_short($q))) ?></button>
                        <?php endforeach; ?>
                    </div>
                    <?php if ($foreign): ?><span class="hint num" data-rp-hint hidden></span><?php endif; ?>
                </div>
    <?php };
    $accountFields = static function () use ($accounts, $only, $cats): void { ?>
                <div class="form-row">
                    <div class="field">
                        <label class="label" for="tx-account" data-account-label><?= te('Account') ?></label>
                        <select class="select" id="tx-account" name="account_id" required><?= account_options($accounts, $only) ?></select>
                    </div>
                    <div class="field" data-show-for="expense income">
                        <label class="label" for="tx-category"><?= te('Category') ?></label>
                        <select class="select" id="tx-category" name="category_id">
                            <option value=""><?= te('Uncategorized') ?></option>
                            <?php foreach ($cats as $c): ?>
                                <option value="<?= (int) $c['id'] ?>" data-type="<?= e($c['type']) ?>"<?= option_look($c['icon'], $c['color']) ?>><?= e(dn($c['name'])) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field" data-show-for="transfer" hidden>
                        <label class="label" for="tx-to"><?= te('To account') ?></label>
                        <select class="select" id="tx-to" name="to_account_id"><?= account_options($accounts) ?></select>
                    </div>
                </div>
    <?php };
    ?>
<div class="modal" id="tx-modal" role="dialog" aria-modal="true" aria-labelledby="tx-modal-title" hidden>
    <div class="modal__dialog">
        <form method="post" action="<?= url('pages/transactions.php') ?>" class="form" autocomplete="off" data-tx-form>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="" data-clear>
            <input type="hidden" name="transfer_id" value="" data-clear>
            <div class="modal__head">
                <div>
                    <h2 class="modal__title" id="tx-modal-title" data-modal-title><?= te('New transaction') ?></h2>
                    <p class="modal__sub"><?= te('Write it down now so you don\'t forget.') ?></p>
                </div>
                <button type="button" class="btn btn-ghost btn-icon btn-sm" data-close aria-label="<?= te('Close') ?>"><i class="ti ti-x"></i></button>
            </div>
            <div class="modal__body form">
                <?php if (!$accounts): ?>
                    <div class="callout callout--warning"><i class="ti ti-alert-triangle"></i><span><?= t('Add an account first on the {link} page.', ['link' => '<a href="' . url('pages/accounts.php') . '">' . te('Accounts') . '</a>']) ?></span></div>
                <?php endif; ?>
                <div class="seg" role="radiogroup" aria-label="<?= te('Type') ?>" data-kind-seg>
                    <label class="seg--expense"><input type="radio" name="kind" value="expense" checked><span><i class="ti ti-arrow-up-right"></i> <?= te('Expense') ?></span></label>
                    <label class="seg--income"><input type="radio" name="kind" value="income"><span><i class="ti ti-arrow-down-left"></i> <?= te('Income') ?></span></label>
                    <label class="seg--transfer"><input type="radio" name="kind" value="transfer"><span><i class="ti ti-arrows-exchange"></i> <?= te('Transfer') ?></span></label>
                </div>
                <?php if ($foreign) { $accountFields(); $amountField(); ?>
                <div class="field" data-received hidden>
                    <label class="label" for="tx-received"><?= te('Amount that arrives') ?></label>
                    <?= money_input('received', '', 'id="tx-received" disabled') ?>
                    <div class="chips"><button type="button" class="chip num" data-use-rate hidden></button></div>
                </div>
                <?php } else { $amountField(); $accountFields(); } ?>
                <div class="field" data-show-for="transfer" hidden>
                    <label class="label" for="tx-fee"><?= te('Transfer fee') ?> <small><?= te('(optional, counted as an expense)') ?></small></label>
                    <?= money_input('fee', '', 'id="tx-fee"') ?>
                </div>
                <div class="form-row">
                    <div class="field">
                        <label class="label" for="tx-date"><?= te('Date') ?></label>
                        <input class="input" type="date" id="tx-date" name="date" value="<?= e(today()) ?>" data-default-today required>
                    </div>
                    <div class="field">
                        <label class="label" for="tx-desc"><?= te('Note') ?> <small><?= te('(optional)') ?></small></label>
                        <input class="input" id="tx-desc" name="description" maxlength="255" placeholder="<?= te('e.g. Lunch with friends') ?>">
                    </div>
                </div>
            </div>
            <div class="modal__foot">
                <button type="button" class="btn btn-secondary" data-close><?= te('Cancel') ?></button>
                <button type="submit" class="btn btn-primary"><i class="ti ti-check"></i> <?= te('Save') ?></button>
                <?php /* after Save (Enter presses a form's first button); CSS puts it on the left */ ?>
                <button type="submit" class="btn btn-danger-ghost modal__delete" name="action" value="delete" formnovalidate data-when-edit hidden data-confirm="<?= te('Delete this entry? The account balance will be recalculated.') ?>" aria-label="<?= te('Delete') ?>"><i class="ti ti-trash"></i> <span><?= te('Delete') ?></span></button>
            </div>
        </form>
    </div>
</div>
    <?php
}

/** Toasts (flash messages) + the shared confirm dialog. */
function render_shared_overlays(): void
{
    ?>
<div class="toast-stack" id="toast-stack" aria-live="polite"></div>
<script type="application/json" id="finote-flash" nonce="<?= csp_nonce() ?>"><?= js_json(take_flashes()) ?></script><?php /* (the nonce is for the rules app.js adds) */ ?>

<?php if (lang() !== 'en'): ?><script type="application/json" id="finote-i18n"><?= js_json(js_strings()) ?></script><?php endif; ?>
<div class="modal" id="confirm-modal" role="dialog" aria-modal="true" aria-labelledby="confirm-title" hidden>
    <div class="modal__dialog modal__dialog--sm">
        <div class="modal__body confirm">
            <span class="confirm__icon" aria-hidden="true"><i class="ti ti-alert-triangle"></i></span>
            <h2 id="confirm-title" class="confirm__title"><?= te('Are you sure?') ?></h2>
            <p class="confirm__text" data-confirm-text></p>
        </div>
        <div class="modal__foot">
            <button type="button" class="btn btn-secondary" data-close><?= te('Cancel') ?></button>
            <button type="button" class="btn btn-danger" data-confirm-ok><?= te('Delete') ?></button>
        </div>
    </div>
</div>
    <?php
}

/** Centered card layout for sign in / sign up. */
function auth_start(string $title, array $opts = []): void
{
    html_head($title, $opts);
    ?>
<body class="auth-body">
<?= empty($opts['wide']) ? auth_streams() : '' ?>
<main class="auth">
    <div class="auth__lang"><?= lang_switch_html() ?></div>
    <?= brand_html(url('index.php'), 'brand brand--lg') ?>
    <section class="auth__panel<?= !empty($opts['wide']) ? ' auth__panel--wide' : '' ?>">
    <?php
}

/** $agree: here people sign in or make an account, so they read what they agree to. */
function auth_end(bool $privacyLink = true, bool $agree = false): void
{
    ?>
    </section>
    <?php if ($privacyLink): ?>
    <p class="auth__legal"><?= $agree ? te('By continuing you agree that Finote stores what you record.') . ' ' : '' ?><a href="<?= url('privacy.php') ?>"><?= te('Privacy') ?></a></p>
    <?php endif; ?>
</main>
    <?php render_shared_overlays(); ?>
<script src="<?= asset('js/app.js') ?>"></script>
<script src="<?= asset('js/forms.js') ?>"></script>
</body>
</html>
    <?php
}

// ---------------------------------------------------------------------------
// Finote as an app (phones: manifest.webmanifest, sw.js; Windows: desktop/, download.php; Settings -> App)
// ---------------------------------------------------------------------------

/** This page is for the Windows app's own window (desktop/main.js puts its name in the User-Agent). */
function in_windows_app(): bool
{
    return str_contains((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), ' FinoteApp/');
}

/** Made by desktop/build.ps1, together with latest.json; people get it from download.php. */
const WINDOWS_SETUP = FINOTE_ROOT . '/desktop/Finote-Setup.exe';

/** The Windows app that can be downloaded: version, sha256, signature. Null when this copy of Finote has none. */
function windows_app(): ?array
{
    $news = dirname(WINDOWS_SETUP) . '/latest.json';
    return is_file(WINDOWS_SETUP) && is_file($news) ? json_decode((string) file_get_contents($news), true) : null;
}

/** android | iphone | windows | computer, from what the browser says it is (an iPad says it is a Mac). */
function visitor_device(): string
{
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    return match (true) {
        stripos($ua, 'Android') !== false => 'android',
        (bool) preg_match('/iPhone|iPad|iPod/', $ua) => 'iphone',
        str_contains($ua, 'Windows NT') => 'windows',
        default => 'computer',
    };
}

function on_phone(): bool
{
    return in_array(visitor_device(), ['android', 'iphone'], true);
}

/** The button that downloads the Windows app and what comes after it, with the names Chrome, Edge and Windows give their buttons. */
function windows_app_html(string $button): string
{
    $size = ['size' => round(filesize(WINDOWS_SETUP) / 1048576) . ' MB'];
    return '<div class="get-app"><a class="' . e($button) . '" href="' . url('download.php') . '" data-file>' . icon('download') . ' ' . te('Download for Windows') . '</a>'
        . '<small>' . (current_user() ? te('Windows 10 or 11, {size}', $size) : te('Windows 10 or 11, {size}. You sign in first.', $size)) . '</small></div>'
        . '<div class="how-to"><ol class="ai-steps"><li>' . te('If your browser calls the file suspicious, choose "Download suspicious file" (Chrome) or "Keep" (Edge). Then open Finote-Setup.exe.') . '</li>'
        . '<li>' . te('If Windows says it protected your PC, choose "More info" and then "Run anyway".') . '</li>'
        . '<li>' . te('Finote opens by itself. Sign in once and you stay signed in.') . '</li></ol>'
        . '<p class="hint">' . te('They ask because Finote is a student project without a paid certificate.') . '</p></div>';
}

/**
 * How to put Finote on a phone, in the words the phones use themselves (Chrome's help "Use web
 * apps", Apple's "Turn a website into an app"). On a phone only the steps for that phone.
 */
function install_steps_html(): string
{
    $site = ['site' => '<strong>' . FINOTE_LINK . '</strong>'];
    $phones = [
        'android' => ['Android', 'brand-android', [
            t('Open {site} in Chrome.', $site),
            te('Tap ⋮ next to the address, then "Install and create shortcut" (older phones: "Add to Home screen").'),
            te('Choose "Install". Finote is now among your apps.'),
        ]],
        'iphone' => ['iPhone', 'brand-apple', [
            t('Open {site} in Safari.', $site),
            te('Tap ⋯ and then Share, or the Share button itself.'),
            te('Choose "Add to Home Screen", leave "Open as Web App" on, and tap Add.'),
        ]],
    ];
    $h = '';
    foreach (on_phone() ? [$phones[visitor_device()]] : $phones as [$name, $ico, $steps]) {
        $h .= '<div class="how-to"><h3>' . icon($ico) . ' ' . $name . '</h3><ol class="ai-steps"><li>' . implode('</li><li>', $steps) . '</li></ol></div>';
    }
    return '<div class="how-tos">' . $h . '</div>';
}

// ---------------------------------------------------------------------------
// Components
// ---------------------------------------------------------------------------

function icon(string $name, string $class = ''): string
{
    return '<i class="ti ti-' . e($name) . ($class ? ' ' . e($class) : '') . '" aria-hidden="true"></i>';
}

/** Colored rounded icon tile using a palette key. size: sm | md | lg */
function icon_tile(string $icon, ?string $color, string $size = 'md'): string
{
    return '<span class="icon-tile icon-tile--' . e($size) . ' c-' . e(palette_key($color)) . '">' . icon($icon) . '</span>';
}

/**
 * Amount with semantic color, in the currency given.
 * kind: income | expense | neutral | auto (sign decides) | transfer
 */
function amount_html($amount, string $kind = 'auto', bool $signed = true, string $cur = 'IDR'): string
{
    $n = (float) $amount;
    if ($kind === 'auto') {
        $kind = $n > 0 ? 'income' : ($n < 0 ? 'expense' : 'neutral');
    }
    $abs = cur_money(abs($n), $cur);
    $prefix = '';
    if ($signed) {
        $prefix = $kind === 'income' ? '+' : ($kind === 'expense' ? '-' : '');
        if ($kind === 'neutral' && $n < 0) {
            $prefix = '-';
        }
    } elseif ($n < 0) {
        $prefix = '-';
    }
    return '<span class="amount amount--' . e($kind) . '">' . $prefix . $abs . '</span>';
}

/**
 * The main figure of a card. $html: as it is printed (escaped), e.g. e(money($n)). A long amount gets
 * smaller instead of leaving its card: see figure_ems().
 */
function figure(string $html, string $class = '', string $tag = 'span'): string
{
    return '<' . $tag . ' class="' . trim('stat__value ' . $class) . '"' . figure_ems($html) . '>' . small_rp($html) . '</' . $tag . '>';
}

/** A printed amount (escaped) with its "Rp" smaller than the digits. Also in app.js: Finote.figure(). */
function small_rp(string $html): string
{
    return (string) preg_replace('/(?<![\w])Rp(?=[\x{a0} ])/u', '<small class="rp">Rp</small>', $html, 1);
}

/** style="--ems:9.35": about how wide a figure is, in em, worked out from its characters (theme.css, "Figures"; Finote.figure() in app.js). */
function figure_ems(string $html): string
{
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $digits = (int) preg_match_all('/\d/', $text);
    $marks = (int) preg_match_all('/[.,]/', $text);
    $spaces = (int) preg_match_all('/[\s\x{a0}]/u', $text);
    $rp = (int) preg_match('/Rp[\s\x{a0}]/u', $text);   // the small one
    return ' style="--ems:' . round($digits * .575 + $marks * .39 + $spaces * .21 + $rp * .85 + (mb_strlen($text) - $digits - $marks - $spaces - 2 * $rp) * .74, 2) . '"';
}

/** The place of a ledger row (ledger_sql()) on the Transactions page, and the way to it: there app.js opens its details. */
function entry_id(array $r): string
{
    return 'entry-' . $r['src'] . '-' . (int) $r['ref_id'];
}

function entry_url(array $r): string
{
    return url('pages/transactions.php', ['month' => substr((string) $r['date'], 0, 7)]) . '#' . entry_id($r);
}

/**
 * Under the amount of a ledger row (ledger_sql()): what it was worth in rupiah, or for a transfer
 * between currencies what arrived on the other side. '' for a rupiah row.
 */
function amount_note_html(int $uid, array $r): string
{
    $cur = account_currency($uid, (int) $r['account_id']);
    $other = $r['kind'] === 'transfer_out' || $r['kind'] === 'transfer_in' ? account_currency($uid, (int) $r['other_account_id']) : $cur;
    if ($other !== $cur) {
        return '<span class="amount-note num">' . ($r['kind'] === 'transfer_in' ? '← ' : '→ ') . e(cur_money(abs((float) $r['other_amount']), $other)) . '</span>';
    }
    return $cur === 'IDR' ? '' : '<span class="amount-note num">≈ ' . e(money(abs((float) $r['rp']))) . '</span>';
}

/** tone: neutral | primary | income | expense | warning | or a palette key */
function badge(string $text, string $tone = 'neutral', ?string $iconName = null): string
{
    $cls = in_array($tone, ['neutral', 'primary', 'income', 'expense', 'warning'], true) ? 'badge-' . $tone : 'badge-color c-' . palette_key($tone);
    return '<span class="badge ' . $cls . '">' . ($iconName ? icon($iconName) . ' ' : '') . e($text) . '</span>';
}

/** state: ok | warning | over | done | primary */
/** $mark: a thin line at that share of the bar (0-100), for example how much of the month is over. */
function progress_bar(float $pct, string $state = 'primary', string $label = '', ?float $mark = null): string
{
    $w = max(0, min(100, $pct));
    return '<div class="progress progress--' . e($state) . '" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="'
        . (int) round($w) . '"' . ($label ? ' aria-label="' . e($label) . '"' : '') . '><div class="progress__bar" style="width:'
        . number_format($w, 2, '.', '') . '%"></div>' . ($mark === null ? '' : '<i class="progress__mark" style="left:' . number_format($mark, 2, '.', '') . '%"></i>') . '</div>';
}

/** The last one in a row of cards (.cards): opens the form for one more. $fill: what the form starts with. */
function add_card(string $title, string $hint, string $modal, array $fill = []): string
{
    return '<button type="button" class="add-card" data-open="' . e($modal) . '" data-title="' . e($title) . '"' . ($fill ? ' data-fill=\'' . attr_json($fill) . '\'' : '') . '>'
        . '<span class="add-card__in"><span class="add-card__plus">' . icon('plus') . '</span><span><strong>' . e($title) . '</strong><small>' . e($hint) . '</small></span></span></button>';
}

function empty_state(string $iconName, string $title, string $body = '', string $actionHtml = ''): string
{
    return '<div class="empty">' . '<span class="empty__icon">' . icon($iconName) . '</span>'
        . '<h3 class="empty__title">' . e($title) . '</h3>'
        . ($body ? '<p class="empty__text">' . e($body) . '</p>' : '')
        . ($actionHtml ? '<div class="empty__action">' . $actionHtml . '</div>' : '') . '</div>';
}

/** ‹ November 2026 › month switcher that keeps the other query params. */
function month_switcher(int $year, int $month, string $param = 'month'): string
{
    $q = $_GET;
    [$py, $pm] = shift_month($year, $month, -1);
    [$ny, $nm] = shift_month($year, $month, 1);
    $self = strtok($_SERVER['REQUEST_URI'] ?? '', '?');
    $link = function (int $y, int $m) use ($q, $param, $self) {
        $q[$param] = ym($y, $m);
        unset($q['page']);
        return e($self . '?' . http_build_query($q));
    };
    $isCurrent = ym($year, $month) === date('Y-m');
    $todayQ = $q;
    unset($todayQ[$param], $todayQ['page']);
    $todayLink = e($self . ($todayQ ? '?' . http_build_query($todayQ) : ''));
    return '<div class="month-switch">'
        . '<a class="btn btn-ghost btn-icon btn-sm" href="' . $link($py, $pm) . '" aria-label="' . te('Previous month') . '">' . icon('chevron-left') . '</a>'
        . '<span class="month-switch__label">' . e(month_name($month) . ' ' . $year) . '</span>'
        . '<a class="btn btn-ghost btn-icon btn-sm" href="' . $link($ny, $nm) . '" aria-label="' . te('Next month') . '">' . icon('chevron-right') . '</a>'
        . ($isCurrent ? '' : '<a class="btn btn-ghost btn-sm" href="' . $todayLink . '">' . te('This month') . '</a>')
        . '</div>';
}

/** <option> list. $selected compared as string. $looks: value => ['icon' => , 'color' => ], for those that have one. */
function options(array $items, $selected = null, ?string $placeholder = null, array $looks = []): string
{
    $h = $placeholder !== null ? '<option value="">' . e($placeholder) . '</option>' : '';
    foreach ($items as $value => $label) {
        $h .= '<option value="' . e($value) . '"' . (isset($looks[$value]) ? option_look($looks[$value]['icon'], $looks[$value]['color']) : '')
            . ((string) $value === (string) $selected ? ' selected' : '') . '>' . e($label) . '</option>';
    }
    return $h;
}

/** What stands before an option when its list is open: an icon in its colour (assets/js/pick.js). */
function option_look(?string $icon, ?string $color): string
{
    return ' data-icon="' . e($icon ?: 'dots') . '" data-tone="' . e(palette_key($color)) . '"';
}

/** Account <select> options with live balance in the label. $placeholder: English, shown translated (null: none). */
/**
 * The dialog that changes a deposit or withdrawal of a goal, or an entry of a debt (Transactions, Savings
 * goals, a debt's page). Posts to pages/transactions.php; plan_edit_button() opens it and fills it in.
 */
function render_plan_modal(int $uid): void
{ ?>
<div class="modal" id="plan-modal" role="dialog" aria-modal="true" aria-labelledby="plan-title" hidden>
    <div class="modal__dialog modal__dialog--sm">
        <form method="post" action="<?= url('pages/transactions.php') ?>" class="form" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="change">
            <input type="hidden" name="saving_id" value="" data-clear>
            <input type="hidden" name="debt_entry_id" value="" data-clear>
            <div class="modal__head">
                <div><h2 class="modal__title" id="plan-title"><?= te('Edit entry') ?></h2><p class="modal__sub" data-text="plan_what"></p></div>
                <button type="button" class="btn btn-ghost btn-icon btn-sm" data-close aria-label="<?= te('Close') ?>"><?= icon('x') ?></button>
            </div>
            <div class="modal__body form">
                <div class="field"><label class="label" for="plan-amount"><?= te('Amount') ?></label>
                    <div class="input-money input-money--lg"><span>Rp</span><input class="input" id="plan-amount" type="text" inputmode="numeric" autocomplete="off" name="amount" data-money required></div></div>
                <div class="field"><label class="label" for="plan-acc"><?= te('Account') ?></label>
                    <select class="select" id="plan-acc" name="account_id"><?= account_options(rupiah_accounts(accounts_with_balance($uid, true)), null, null) ?><option value=""><?= te('Outside Finote') ?></option></select></div>
                <div class="form-row">
                    <div class="field"><label class="label" for="plan-date"><?= te('Date') ?></label><input class="input" type="date" id="plan-date" name="date" required></div>
                    <div class="field"><label class="label" for="plan-note"><?= te('Note') ?></label><input class="input" id="plan-note" name="note" maxlength="255" placeholder="<?= te('Optional') ?>"></div>
                </div>
            </div>
            <div class="modal__foot">
                <button type="button" class="btn btn-secondary" data-close><?= te('Cancel') ?></button>
                <button type="submit" class="btn btn-primary"><?= icon('check') ?> <?= te('Save') ?></button>
            </div>
        </form>
    </div>
</div>
<?php }

/** $src: saving | debt; $en: id, account_id, amount, date, note; $what: "Deposit · Laptop". */
function plan_edit_button(string $src, array $en, string $what, string $attrs = ''): string
{
    return '<button type="button" class="btn btn-ghost btn-icon btn-sm"' . $attrs . ' data-open="plan-modal" data-fill=\'' . attr_json([
        $src === 'saving' ? 'saving_id' : 'debt_entry_id' => (int) $en['id'], 'account_id' => $en['account_id'] ?? '', 'amount' => (float) $en['amount'],
        'date' => substr((string) $en['date'], 0, 10), 'note' => (string) $en['note'], 'plan_what' => $what]) . '\' aria-label="' . te('Edit') . '">' . icon('pencil') . '</button>';
}

/** Archived accounts in the list can't be chosen, but an entry that is on one stays there when it is changed. */
function account_options(array $accounts, $selected = null, ?string $placeholder = 'Choose account'): string
{
    $h = $placeholder !== null ? '<option value="">' . te($placeholder) . '</option>' : '';
    foreach ($accounts as $a) {
        $cur = $a['currency'] ?? 'IDR';   // for other currencies app.js also needs the rate
        $h .= '<option value="' . (int) $a['id'] . '"' . ($cur === 'IDR' ? '' : ' data-cur="' . e($cur) . '" data-rate="' . e((string) fx_rate($cur)) . '"')
            . option_look($a['type_icon'], $a['color']) . ((string) $a['id'] === (string) $selected ? ' selected' : '') . (empty($a['is_archived']) ? '' : ' hidden') . '>'
            . e(dn($a['name']) . ' · ' . cur_money($a['balance'], $cur)) . '</option>';
    }
    return $h;
}

/** Radio swatches for choosing a palette color. */
function color_picker(string $name, ?string $selected = 'green'): string
{
    $h = '<div class="swatches" role="radiogroup">';
    foreach (PALETTE as $key => $label) {
        $h .= '<label class="swatch c-' . $key . '" title="' . te($label) . '"><input type="radio" name="' . e($name) . '" value="' . $key . '"'
            . ($key === palette_key($selected, 'green') ? ' checked' : '') . '><span></span><span class="sr-only">' . te($label) . '</span></label>';
    }
    return $h . '</div>';
}

/** Radio grid of icons. */
function icon_picker(string $name, array $icons, ?string $selected = null): string
{
    $selected = $selected ?? $icons[0];
    $h = '<div class="icon-pick" role="radiogroup">';
    foreach ($icons as $i) {
        $h .= '<label class="icon-pick__item" title="' . e($i) . '"><input type="radio" name="' . e($name) . '" value="' . e($i) . '"'
            . ($i === $selected ? ' checked' : '') . '><span>' . icon($i) . '</span></label>';
    }
    return $h . '</div>';
}

/** Money input with "Rp" prefix. Extra attrs as raw string. */
function money_input(string $name, $value = '', string $attrs = ''): string
{
    $v = ($value === '' || $value === null) ? '' : money_plain($value);
    return '<div class="input-money"><span>Rp</span><input type="text" inputmode="numeric" autocomplete="off" class="input" name="'
        . e($name) . '" value="' . e($v) . '" placeholder="0" data-money ' . $attrs . '></div>';
}

/** Simple pagination links keeping other query params. */
function pagination(int $page, int $pages): string
{
    if ($pages <= 1) {
        return '';
    }
    $q = $_GET;
    $self = strtok($_SERVER['REQUEST_URI'] ?? '', '?');
    $link = function (int $p) use ($q, $self) {
        $q['page'] = $p;
        return e($self . '?' . http_build_query($q));
    };
    $h = '<nav class="pagination" aria-label="' . te('Pages') . '">';
    $h .= $page > 1 ? '<a class="btn btn-secondary btn-sm" href="' . $link($page - 1) . '">' . icon('chevron-left') . ' ' . te('Previous') . '</a>' : '<span></span>';
    $h .= '<span class="pagination__info">' . te('Page {page} of {pages}', ['page' => $page, 'pages' => $pages]) . '</span>';
    $h .= $page < $pages ? '<a class="btn btn-secondary btn-sm" href="' . $link($page + 1) . '">' . te('Next') . ' ' . icon('chevron-right') . '</a>' : '<span></span>';
    return $h . '</nav>';
}
