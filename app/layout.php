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
        'Overview' => [
            'dashboard'    => ['Dashboard', 'smart-home', 'pages/dashboard.php'],
            'transactions' => ['Transactions', 'arrows-exchange', 'pages/transactions.php'],
            'accounts'     => ['Accounts', 'wallet', 'pages/accounts.php'],
        ],
        'Planning' => [
            'budgets' => ['Budgets', 'chart-donut', 'pages/budgets.php'],
            'savings' => ['Savings goals', 'pig-money', 'pages/savings.php'],
            'debts'   => ['Debts', 'file-invoice', 'pages/debts.php'],
        ],
        'Insights' => [
            'reports' => ['Reports', 'chart-histogram', 'pages/reports.php'],
            'health'  => ['Money health', 'heart-rate-monitor', 'pages/health.php'],
        ],
    ];
}

const MONEY_TIPS = [
    ['Pay yourself first', 'Move money to savings on payday, before you start spending.'],
    ['The 50/30/20 rule', 'Try 50% needs, 30% wants and 20% savings of your income.'],
    ['Emergency fund', 'Aim for 3 to 6 months of spending kept somewhere easy to reach.'],
    ['Small leaks add up', 'Rp 25.000 coffee a day is about Rp 750.000 a month.'],
    ['Wait 24 hours', 'For anything you did not plan to buy, sleep on it first.'],
    ['Review weekly', 'Five minutes every Sunday keeps your notes accurate.'],
    ['Name your goals', 'A goal with a name and a date is much easier to save for.'],
];

/** opts: styles (extra css), theme ('light' | 'dark', app pages only) */
function html_head(string $title, array $opts = []): void
{
    $theme = ($opts['theme'] ?? 'light') === 'dark' ? 'dark' : 'light';
    ?>
<!doctype html>
<html lang="en" data-theme="<?= $theme ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="<?= $theme === 'dark' ? '#0D1411' : '#1E7F5C' ?>">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <meta name="base-url" content="<?= e(base_url()) ?>">
    <title><?= e($title) ?> · Finote</title>
    <link rel="icon" href="<?= asset('images/favicon.svg') ?>" type="image/svg+xml">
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

/** Open an app page (sidebar + topbar). opts: subtitle, actions (raw HTML), styles, no_fab */
function page_start(string $title, string $active = '', array $opts = []): void
{
    $user = current_user();
    $GLOBALS['__finote_page_opts'] = $opts;
    $GLOBALS['__finote_active'] = $active;
    $overdue = $user ? (int) scalar("SELECT COUNT(*) FROM debts WHERE user_id = ? AND status = 'active' AND due_date < ?", [$user['id'], today()]) : 0;
    $tip = MONEY_TIPS[(int) date('z') % count(MONEY_TIPS)];
    html_head($title, $opts + ['theme' => $user['theme'] ?? 'light']);
    ?>
<body class="app-body">
<div class="app">
    <aside class="sidebar" id="sidebar" aria-label="Main navigation">
        <?= brand_html(url('pages/dashboard.php')) ?>
        <nav class="nav">
            <?php foreach (nav_items() as $group => $items): ?>
                <span class="nav__label"><?= e($group) ?></span>
                <?php foreach ($items as $key => [$label, $icon, $href]): ?>
                    <a href="<?= url($href) ?>" class="nav__item<?= $key === $active ? ' is-active' : '' ?>"<?= $key === $active ? ' aria-current="page"' : '' ?>>
                        <i class="ti ti-<?= e($icon) ?>" aria-hidden="true"></i>
                        <span><?= e($label) ?></span>
                        <?php if ($key === 'debts' && $overdue > 0): ?><span class="nav__badge" title="Overdue"><?= $overdue ?></span><?php endif; ?>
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
                <i class="ti ti-settings" aria-hidden="true"></i><span>Settings</span>
            </a>
            <div class="user-card">
                <span class="avatar"><?= e(initials($user['fullname'] ?? 'U')) ?></span>
                <span class="user-card__text">
                    <strong><?= e($user['fullname'] ?? '') ?></strong>
                    <small><?= e($user['email'] ?? '') ?></small>
                </span>
                <form method="post" action="<?= url('auth/logout.php') ?>" data-confirm="Sign out of Finote?" data-confirm-label="Sign out" data-confirm-tone="primary">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-ghost btn-icon btn-sm" aria-label="Sign out" title="Sign out"><i class="ti ti-logout"></i></button>
                </form>
            </div>
        </div>
    </aside>
    <div class="sidebar-scrim" data-sidebar-close></div>

    <div class="main">
        <header class="topbar">
            <button type="button" class="btn btn-ghost btn-icon topbar__menu" data-sidebar-open aria-label="Open menu"><i class="ti ti-menu-2"></i></button>
            <div class="topbar__title">
                <h1><?= e($title) ?></h1>
                <?php if (!empty($opts['subtitle'])): ?><p><?= e($opts['subtitle']) ?></p><?php endif; ?>
            </div>
            <div class="topbar__actions">
                <?= $opts['actions'] ?? '' ?>
                <span class="topbar__date"><i class="ti ti-calendar"></i><?= e(date('D, j M Y')) ?></span>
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
        <button type="button" class="fab" data-open="tx-modal" data-title="New transaction" aria-label="Add a transaction"><i class="ti ti-plus"></i><span>Add</span></button>
    <?php endif; ?>
    <?php if ($uid) { echo tabbar_html((string) ($GLOBALS['__finote_active'] ?? '')); } ?>
    <?php if ($uid) { render_tx_modal($uid); } ?>
    <?php render_shared_overlays(); ?>
    <?php if (!empty($opts['charts'])): ?><script src="<?= CDN_CHARTS ?>" integrity="<?= CDN_CHARTS_SRI ?>" crossorigin="anonymous"></script><?php endif; ?>
<script src="<?= asset('js/app.js') ?>"></script>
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
            . '<i class="ti ti-' . $icon . '" aria-hidden="true"></i><span>' . $label . '</span></a>';
    };
    $inBar = in_array($active, ['dashboard', 'transactions', 'budgets'], true);
    return '<nav class="tabbar" aria-label="Quick menu">'
        . $item('dashboard', 'Home', 'smart-home', 'pages/dashboard.php')
        . $item('transactions', 'Activity', 'arrows-exchange', 'pages/transactions.php')
        . '<button type="button" class="tabbar__add" data-open="tx-modal" data-title="New transaction" aria-label="Add a transaction"><i class="ti ti-plus" aria-hidden="true"></i></button>'
        . $item('budgets', 'Budgets', 'chart-donut', 'pages/budgets.php')
        . '<button type="button" class="tabbar__item' . ($inBar ? '' : ' is-active') . '" data-sidebar-open aria-label="Open menu"><i class="ti ti-menu-2" aria-hidden="true"></i><span>Menu</span></button>'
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
    $accounts = accounts_with_balance($uid);
    $cats = categories_for($uid);
    ?>
<div class="modal" id="tx-modal" role="dialog" aria-modal="true" aria-labelledby="tx-modal-title" hidden>
    <div class="modal__dialog">
        <form method="post" action="<?= url('pages/transactions.php') ?>" class="form" data-tx-form>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="" data-clear>
            <input type="hidden" name="transfer_id" value="" data-clear>
            <div class="modal__head">
                <div>
                    <h2 class="modal__title" id="tx-modal-title" data-modal-title>New transaction</h2>
                    <p class="modal__sub">Write it down now so you don't forget.</p>
                </div>
                <button type="button" class="btn btn-ghost btn-icon btn-sm" data-close aria-label="Close"><i class="ti ti-x"></i></button>
            </div>
            <div class="modal__body form">
                <?php if (!$accounts): ?>
                    <div class="callout callout--warning"><i class="ti ti-alert-triangle"></i><span>Add an account first on the <a href="<?= url('pages/accounts.php') ?>">Accounts</a> page.</span></div>
                <?php endif; ?>
                <div class="seg" role="radiogroup" aria-label="Type" data-kind-seg>
                    <label class="seg--expense"><input type="radio" name="kind" value="expense" checked><span><i class="ti ti-arrow-up-right"></i> Expense</span></label>
                    <label class="seg--income"><input type="radio" name="kind" value="income"><span><i class="ti ti-arrow-down-left"></i> Income</span></label>
                    <label class="seg--transfer"><input type="radio" name="kind" value="transfer"><span><i class="ti ti-arrows-exchange"></i> Transfer</span></label>
                </div>
                <div class="field">
                    <label class="label" for="tx-amount">Amount</label>
                    <div class="input-money input-money--lg"><span>Rp</span><input class="input" id="tx-amount" type="text" inputmode="numeric" autocomplete="off" name="amount" placeholder="0" data-money required></div>
                    <div class="chips">
                        <?php foreach ([10000, 25000, 50000, 100000, 500000] as $q): ?>
                            <button type="button" class="chip" data-quick-amount="<?= $q ?>">+<?= e(money_short($q)) ?></button>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="form-row">
                    <div class="field">
                        <label class="label" for="tx-account" data-account-label>Account</label>
                        <select class="select" id="tx-account" name="account_id" required><?= account_options($accounts) ?></select>
                    </div>
                    <div class="field" data-show-for="expense income">
                        <label class="label" for="tx-category">Category</label>
                        <select class="select" id="tx-category" name="category_id">
                            <option value="">Uncategorized</option>
                            <?php foreach ($cats as $c): ?>
                                <option value="<?= (int) $c['id'] ?>" data-type="<?= e($c['type']) ?>"><?= e($c['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field" data-show-for="transfer" hidden>
                        <label class="label" for="tx-to">To account</label>
                        <select class="select" id="tx-to" name="to_account_id"><?= account_options($accounts) ?></select>
                    </div>
                </div>
                <div class="field" data-show-for="transfer" hidden>
                    <label class="label" for="tx-fee">Transfer fee <small>(optional, counted as an expense)</small></label>
                    <?= money_input('fee', '', 'id="tx-fee"') ?>
                </div>
                <div class="form-row">
                    <div class="field">
                        <label class="label" for="tx-date">Date</label>
                        <input class="input" type="date" id="tx-date" name="date" value="<?= e(today()) ?>" data-default-today required>
                    </div>
                    <div class="field">
                        <label class="label" for="tx-desc">Note <small>(optional)</small></label>
                        <input class="input" id="tx-desc" name="description" maxlength="255" placeholder="e.g. Lunch with friends">
                    </div>
                </div>
            </div>
            <div class="modal__foot">
                <button type="button" class="btn btn-secondary" data-close>Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="ti ti-check"></i> Save</button>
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
<script nonce="<?= csp_nonce() ?>">window.FINOTE_FLASH = <?= js_json(take_flashes()) ?>;</script>
<div class="modal" id="confirm-modal" role="dialog" aria-modal="true" aria-labelledby="confirm-title" hidden>
    <div class="modal__dialog modal__dialog--sm">
        <div class="modal__body confirm">
            <span class="confirm__icon" aria-hidden="true"><i class="ti ti-alert-triangle"></i></span>
            <h2 id="confirm-title" class="confirm__title">Are you sure?</h2>
            <p class="confirm__text" data-confirm-text></p>
        </div>
        <div class="modal__foot">
            <button type="button" class="btn btn-secondary" data-close>Cancel</button>
            <button type="button" class="btn btn-danger" data-confirm-ok>Delete</button>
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
<main class="auth">
    <?= brand_html(url('index.php'), 'brand brand--lg') ?>
    <section class="auth__panel<?= !empty($opts['wide']) ? ' auth__panel--wide' : '' ?>">
    <?php
}

function auth_end(bool $privacyLink = true): void
{
    ?>
    </section>
    <?php if ($privacyLink): ?>
    <p class="auth__legal"><a href="<?= url('privacy.php') ?>">Privacy</a></p>
    <?php endif; ?>
</main>
    <?php render_shared_overlays(); ?>
<script src="<?= asset('js/app.js') ?>"></script>
</body>
</html>
    <?php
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
 * Amount with semantic color.
 * kind: income | expense | neutral | auto (sign decides) | transfer
 */
function amount_html($amount, string $kind = 'auto', bool $signed = true): string
{
    $n = (float) $amount;
    if ($kind === 'auto') {
        $kind = $n > 0 ? 'income' : ($n < 0 ? 'expense' : 'neutral');
    }
    $abs = money(abs($n));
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

/** tone: neutral | primary | income | expense | warning | or a palette key */
function badge(string $text, string $tone = 'neutral', ?string $iconName = null): string
{
    $cls = in_array($tone, ['neutral', 'primary', 'income', 'expense', 'warning'], true) ? 'badge-' . $tone : 'badge-color c-' . palette_key($tone);
    return '<span class="badge ' . $cls . '">' . ($iconName ? icon($iconName) . ' ' : '') . e($text) . '</span>';
}

/** state: ok | warning | over | done | primary */
function progress_bar(float $pct, string $state = 'primary', string $label = ''): string
{
    $w = max(0, min(100, $pct));
    return '<div class="progress progress--' . e($state) . '" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="'
        . (int) round($w) . '"' . ($label ? ' aria-label="' . e($label) . '"' : '') . '><div class="progress__bar" style="width:'
        . number_format($w, 2, '.', '') . '%"></div></div>';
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
        . '<a class="btn btn-ghost btn-icon btn-sm" href="' . $link($py, $pm) . '" aria-label="Previous month">' . icon('chevron-left') . '</a>'
        . '<span class="month-switch__label">' . e(month_name($month) . ' ' . $year) . '</span>'
        . '<a class="btn btn-ghost btn-icon btn-sm" href="' . $link($ny, $nm) . '" aria-label="Next month">' . icon('chevron-right') . '</a>'
        . ($isCurrent ? '' : '<a class="btn btn-ghost btn-sm" href="' . $todayLink . '">This month</a>')
        . '</div>';
}

/** <option> list. $selected compared as string. */
function options(array $items, $selected = null, ?string $placeholder = null): string
{
    $h = $placeholder !== null ? '<option value="">' . e($placeholder) . '</option>' : '';
    foreach ($items as $value => $label) {
        $h .= '<option value="' . e($value) . '"' . ((string) $value === (string) $selected ? ' selected' : '') . '>' . e($label) . '</option>';
    }
    return $h;
}

/** Account <select> options with live balance in the label. */
function account_options(array $accounts, $selected = null, ?string $placeholder = 'Choose account'): string
{
    $h = $placeholder !== null ? '<option value="">' . e($placeholder) . '</option>' : '';
    foreach ($accounts as $a) {
        $h .= '<option value="' . (int) $a['id'] . '" data-balance="' . e((string) round((float) $a['balance'])) . '"'
            . ((string) $a['id'] === (string) $selected ? ' selected' : '') . '>'
            . e($a['name'] . ' · ' . money($a['balance'])) . '</option>';
    }
    return $h;
}

/** Radio swatches for choosing a palette color. */
function color_picker(string $name, ?string $selected = 'green'): string
{
    $h = '<div class="swatches" role="radiogroup">';
    foreach (PALETTE as $key => $label) {
        $h .= '<label class="swatch c-' . $key . '" title="' . e($label) . '"><input type="radio" name="' . e($name) . '" value="' . $key . '"'
            . ($key === palette_key($selected, 'green') ? ' checked' : '') . '><span></span><span class="sr-only">' . e($label) . '</span></label>';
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
    $h = '<nav class="pagination" aria-label="Pages">';
    $h .= $page > 1 ? '<a class="btn btn-secondary btn-sm" href="' . $link($page - 1) . '">' . icon('chevron-left') . ' Previous</a>' : '<span></span>';
    $h .= '<span class="pagination__info">Page ' . $page . ' of ' . $pages . '</span>';
    $h .= $page < $pages ? '<a class="btn btn-secondary btn-sm" href="' . $link($page + 1) . '">Next ' . icon('chevron-right') . '</a>' : '<span></span>';
    return $h . '</nav>';
}
