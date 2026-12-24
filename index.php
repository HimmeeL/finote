<?php
/**
 * Public landing page. Guests see Sign in / Get started; a signed-in user sees "Open dashboard".
 * Every figure is illustrative sample data (it never reads the user's finances).
 */
require __DIR__ . '/app/bootstrap.php';

$user = current_user();
$signedIn = $user !== null;
$dash = url('pages/dashboard.php');
$signup = url('auth/signup.php');
$login = url('auth/login.php');

// One sample month: income = every flow added up.
$flows = [
    [t('Housing'), 1500000, '#9C4A7F'],
    [t('Food & drinks'), 1280000, '#E2569B'],
    [t('Bills'), 735000, '#DDB521'],
    [t('Transport'), 410000, '#84B814'],
    [t('Shopping'), 310000, '#16A08A'],
    [t('You keep'), 3265000, '#1E7F5C'],
];
$income = array_sum(array_column($flows, 1));

$heat = [0, 1, 0, 2, 1, 0, 3, 1, 0, 1, 4, 0, 1, 2, 0, 1, 1, 0, 2, 3, 1, 0, 0, 1, 2, 1, 0, 1];
$steps = [
    ['user-plus', t('Create your account'), t('Name, email, password. A Cash account and everyday categories are ready for you.')],
    ['pencil', t('Write down what happens'), t('Add your accounts, then record income, spending and transfers as they happen.')],
    ['chart-arcs', t('See where it goes'), t('Budgets, goals and reports fill themselves in from what you recorded.')],
];

/** A heading: a word with a hyphen in it ("lama-lama") never breaks there. */
$heading = static fn (string $text): string => preg_replace('/[^\s<>]+-[^\s<>]+/u', '<span class="nowrap">$0</span>', te($text));

html_head(t('Personal finance, made clear'), ['styles' => ['css/landing.css']]);
?>
<body class="lp-body">
<script nonce="<?= csp_nonce() ?>">document.documentElement.classList.add('lp-js');</script>
<a class="lp-skip btn btn-primary btn-sm" href="#main"><?= te('Skip to content') ?></a>

<header class="lp-nav" id="top">
    <div class="lp-nav__pill">
        <?= brand_html('#top', 'brand lp-brand') ?>
        <nav class="lp-nav__links" aria-label="<?= te('Page sections') ?>">
            <a href="#features"><?= te('Features') ?></a>
            <a href="#simulator"><?= te('Simulator') ?></a>
            <a href="#how"><?= te('How it works') ?></a>
            <a href="#app"><?= te('App') ?></a>
        </nav>
        <div class="lp-nav__actions">
            <?= lang_switch_html('lp-hide-sm') ?>
            <?php if ($signedIn): ?>
                <a class="lp-btn lp-btn--sm" href="<?= $dash ?>"><?= te('Open dashboard') ?></a>
            <?php else: ?>
                <a class="btn btn-ghost lp-hide-sm" href="<?= $login ?>"><?= te('Sign in') ?></a>
                <a class="lp-btn lp-btn--sm" href="<?= $signup ?>"><?= te('Get started') ?></a>
            <?php endif; ?>
            <div class="dropdown lp-show-sm">
                <button type="button" class="btn btn-ghost btn-icon" data-dropdown aria-expanded="false" aria-label="<?= te('Open menu') ?>"><?= icon('menu-2') ?></button>
                <div class="dropdown__menu">
                    <a class="dropdown__item" href="#features"><?= icon('layout-grid') ?> <?= te('Features') ?></a>
                    <a class="dropdown__item" href="#simulator"><?= icon('calculator') ?> <?= te('Simulator') ?></a>
                    <a class="dropdown__item" href="#how"><?= icon('list-numbers') ?> <?= te('How it works') ?></a>
                    <a class="dropdown__item" href="#app"><?= icon('device-mobile') ?> <?= te('App') ?></a>
                    <?php if (!$signedIn): ?><div class="dropdown__sep"></div><a class="dropdown__item" href="<?= $login ?>"><?= icon('login-2') ?> <?= te('Sign in') ?></a><?php endif; ?>
                    <div class="dropdown__sep"></div>
                    <div class="dropdown__lang"><span><?= icon('language') ?> <?= te('Language') ?></span><?= lang_switch_html() ?></div>
                </div>
            </div>
        </div>
    </div>
</header>

<main id="main" tabindex="-1">
    <section class="lp-hero">
        <div class="lp-aurora" aria-hidden="true"><i></i><i></i><i></i><i></i></div>
        <div class="lp-float" aria-hidden="true">
            <div><div class="lp-float__c lp-float__c--worth">
                <span><?= te('Net worth') ?></span><b class="num"><?= e(money(28945500)) ?></b>
                <?= spark_line([18.2, 19.1, 18.7, 20.4, 21.9, 21.5, 23.8, 24.6, 26.9, 28.9]) ?>
            </div></div>
            <div><div class="lp-float__c lp-float__c--budget">
                <span><?= te('Food & drinks') ?><b>64%</b></span>
                <i><em></em></i>
            </div></div>
            <div><div class="lp-float__c lp-float__c--goal">
                <div class="ring ring--icon c-teal" style="--p:60"><?= icon('device-laptop') ?></div>
                <div><span><?= te('New laptop') ?></span><b class="num"><?= e(money(6000000)) ?></b></div>
            </div></div>
            <div><div class="lp-float__c lp-float__c--debt">
                <em>R</em>
                <div><span><?= te('Rani owes you') ?></span><b class="num">+<?= e(money(150000)) ?></b></div>
            </div></div>
        </div>
        <div class="lp-container lp-hero__copy">
            <h1><?= t('Know where every {rupiah} goes.', ['rupiah' => '<span class="lp-grad">rupiah</span>']) ?></h1>
            <p><?= te('Accounts, budgets, savings goals and debts in one calm place. You write it down, Finote does the math.') ?></p>
            <div class="lp-hero__ctas">
                <?php if ($signedIn): ?>
                    <a class="lp-btn" href="<?= $dash ?>"><?= te('Open dashboard') ?> <?= icon('arrow-right') ?></a>
                    <span class="text-2"><?= t('Signed in as {name}', ['name' => '<strong>' . e($user['fullname']) . '</strong>']) ?></span>
                <?php else: ?>
                    <a class="lp-btn" href="<?= $signup ?>"><?= te('Get started') ?> <?= icon('arrow-right') ?></a>
                    <a class="lp-btn lp-btn--glass" href="#features"><?= te('See features') ?></a>
                <?php endif; ?>
            </div>
        </div>
        <div class="lp-container">
            <figure class="lp-flow">
                <figcaption class="lp-flow__head">
                    <span><strong><?= te('One month of money') ?></strong><small><?= te('Sample data') ?></small></span>
                    <span class="lp-flow__in"><small><?= te('Income') ?></small><strong class="num"><?= e(money($income)) ?></strong></span>
                </figcaption>
                <?= flow_html($flows) ?>
            </figure>
        </div>
    </section>

    <section class="lp-section" id="features" aria-labelledby="features-title">
        <div class="lp-container">
            <div class="lp-head" data-reveal>
                <h2 id="features-title"><?= $heading('Everything your money touches') ?></h2>
                <p><?= te('What came in, what went out, where it sits now and what is coming next.') ?></p>
            </div>
            <div class="lp-bento">
                <article class="lp-tile lp-tile--accounts" data-reveal>
                    <div class="lp-tile__text"><h3><?= te('All your accounts, one balance') ?></h3><p><?= te('Bank, e-wallet, cash and investments. Every balance is worked out from its own history.') ?></p></div>
                    <div class="lp-cards" aria-hidden="true">
                        <div class="lp-cards__c"><span><?= icon('cash') ?> <?= te('Cash') ?></span><b class="num"><?= e(money(650000)) ?></b></div>
                        <div class="lp-cards__c"><span><?= icon('device-mobile') ?> GoPay</span><b class="num"><?= e(money(865000)) ?></b></div>
                        <div class="lp-cards__c"><span><?= icon('building-bank') ?> BCA</span><b class="num"><?= e(money(16950000)) ?></b><?= spark_line([9.2, 9.0, 8.1, 7.6, 14.9, 14.2, 13.1, 12.7, 12.2, 17.6, 17.1, 16.9]) ?></div>
                    </div>
                </article>

                <article class="lp-tile lp-tile--health" data-reveal>
                    <div class="lp-gauge" aria-hidden="true">
                        <svg viewBox="0 0 200 116"><defs><linearGradient id="gg"><stop stop-color="#E89AC0"/><stop offset=".5" stop-color="#C9DE6A"/><stop offset="1" stop-color="#1E9A6B"/></linearGradient></defs>
                            <path d="M14 104a86 86 0 0 1 172 0" fill="none" stroke="#fff" stroke-opacity=".7" stroke-width="18" stroke-linecap="round"/>
                            <path class="lp-gauge__arc" pathLength="100" d="M14 104a86 86 0 0 1 172 0" fill="none" stroke="url(#gg)" stroke-width="18" stroke-linecap="round"/></svg>
                        <b>82</b>
                    </div>
                    <div class="lp-tile__text"><h3><?= te('Money health score') ?></h3><p><?= te('Saving rate, budgets, emergency cushion and debts in one number, with a tip for each.') ?></p></div>
                </article>

                <article class="lp-tile lp-tile--goal" data-reveal>
                    <div class="lp-ring" aria-hidden="true"><svg viewBox="0 0 120 120"><defs><linearGradient id="gr" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#16A08A"/><stop offset="1" stop-color="#B5D63D"/></linearGradient></defs><circle cx="60" cy="60" r="50"/><circle class="lp-ring__v" pathLength="100" cx="60" cy="60" r="50" stroke="url(#gr)"/></svg><i class="ti ti-device-laptop"></i></div>
                    <div class="lp-tile__text"><h3><?= te('Savings goals') ?></h3><p><?= te('Give it a target and a date. Finote tells you how much to put aside each month.') ?></p></div>
                </article>

                <article class="lp-tile lp-tile--budget" data-reveal>
                    <div class="lp-tile__text"><h3><?= te('Budgets that answer back') ?></h3><p><?= te('What is spent, what is left and how much a day you can still use.') ?></p></div>
                    <div class="lp-bars" aria-hidden="true">
                        <?php foreach ([[t('Food & drinks'), 64], [t('Transport'), 82], [t('Shopping'), 41]] as [$nm, $p]): ?>
                            <div><span><?= e($nm) ?><b><?= $p ?>%</b></span><i><em style="--w:<?= $p ?>%"></em></i></div>
                        <?php endforeach; ?>
                    </div>
                </article>

                <article class="lp-tile lp-tile--cal" data-reveal>
                    <div class="lp-heat" aria-hidden="true"><?php foreach ($heat as $i => $l): ?><i data-l="<?= $l ?>" style="--i:<?= $i ?>"></i><?php endforeach; ?></div>
                    <div class="lp-tile__text"><h3><?= te('Spending calendar') ?></h3><p><?= te('Spot expensive days and celebrate the no-spend ones.') ?></p></div>
                </article>

                <article class="lp-tile lp-tile--debt" data-reveal>
                    <div class="lp-tile__text"><h3><?= te('Debts and receivables') ?></h3><p><?= te('Partial payments, due dates and what is still left, for both sides.') ?></p></div>
                    <div class="lp-people" aria-hidden="true">
                        <div><b>R</b><span><?= te('Rani owes you') ?><small><?= te('Due in 3 days') ?></small></span><em class="text-income"><?= e(money(150000)) ?></em></div>
                        <div><b>D</b><span><?= te('You owe Dimas') ?><small><?= te('2 of 3 paid') ?></small></span><em class="text-expense"><?= e(money(200000)) ?></em></div>
                    </div>
                </article>

                <article class="lp-tile lp-tile--quick" data-reveal>
                    <div class="lp-tile__text"><h3><?= te('Add it in seconds') ?></h3><p><?= te('One button on every page, one-tap amounts, and the N key when you are on a laptop.') ?></p></div>
                    <div class="lp-quick" aria-hidden="true"><span class="num">Rp 25.000</span><div><i>+10 rb</i><i class="is-on">+25 rb</i><i>+50 rb</i></div></div>
                </article>
            </div>
        </div>
    </section>

    <section class="lp-section" id="simulator" aria-labelledby="sim-title">
        <div class="lp-container">
            <div class="lp-sim" data-reveal>
                <div class="lp-sim__copy">
                    <h2 id="sim-title"><?= $heading('A little each month adds up') ?></h2>
                    <p><?= te('Drag to see what a year of saving looks like.') ?></p>
                    <label for="lp-range"><?= te('Every month') ?> <output for="lp-range" data-sim-month><?= e(money(1000000)) ?></output></label>
                    <input class="lp-range" id="lp-range" type="range" min="100000" max="2000000" step="100000" value="1000000">
                    <p class="lp-sim__note" data-sim-note aria-live="polite"><?= te('A {price} laptop in {n} months.', ['price' => money(10000000), 'n' => 10]) ?></p>
                </div>
                <div class="lp-sim__chart">
                    <span><?= te('After 12 months') ?></span>
                    <strong class="num" data-sim-year><?= e(money(12000000)) ?></strong>
                    <div class="lp-sim__bars" aria-hidden="true"><b><span><?= icon('device-laptop') ?> <?= e(money(10000000)) ?></span></b><?php for ($i = 1; $i <= 12; $i++): ?><i data-m="<?= $i ?>" style="--h:<?= round($i / 12 * 50, 1) ?>%"></i><?php endfor; ?></div>
                </div>
            </div>
        </div>
    </section>

    <section class="lp-section" id="how" aria-labelledby="how-title">
        <div class="lp-container">
            <div class="lp-head" data-reveal>
                <h2 id="how-title"><?= $heading('Ready in three steps') ?></h2>
                <p><?= te('No bank connection and no spreadsheet.') ?></p>
            </div>
            <ol class="lp-steps">
                <?php foreach ($steps as [$ico, $title, $body]): ?>
                    <li data-reveal><span class="lp-steps__dot" aria-hidden="true"><?= icon($ico) ?></span><h3><?= e($title) ?></h3><p><?= e($body) ?></p></li>
                <?php endforeach; ?>
            </ol>
        </div>
    </section>

    <section class="lp-section" id="app" aria-label="<?= te('Finote as an app') ?>">
        <div class="lp-container">
            <?php $windows = visitor_device() === 'windows' && windows_app(); if ($windows): ?>
            <div class="lp-app lp-app--windows only-browser" data-reveal>
                <div class="lp-app__copy">
                    <h2><?= $heading('Finote for Windows') ?></h2>
                    <p><?= te('A program of its own: it opens from the Start menu, stays signed in, and always shows the newest Finote.') ?></p>
                    <?= windows_app_html('lp-btn') ?>
                </div>
                <div class="lp-app__window" aria-hidden="true">
                    <div><img src="<?= asset('images/app/icon-192.png') ?>" width="16" height="16" alt="" loading="lazy">Finote</div>
                    <img src="<?= asset('images/app/window-' . lang() . '.webp') ?>" width="1600" height="1000" alt="" loading="lazy">
                </div>
            </div>
            <?php endif; ?>
            <div class="lp-app" data-reveal>
                <div class="lp-app__copy">
                    <h2><?= $heading('Finote on your phone') ?></h2>
                    <p><?= te('The same Finote with its own icon, full screen, and always the newest version. No app store needed.') ?></p>
                    <?php if (on_phone()): ?>
                    <div class="only-browser" data-install hidden><button type="button" class="lp-btn"><?= icon('download') ?> <?= te('Install Finote') ?></button></div>
                    <?= install_steps_html() ?>
                    <?php else: ?>
                    <div class="scan">
                        <img src="<?= asset('images/app/qr.svg') ?>" width="132" height="132" alt="<?= te('QR code for {site}', ['site' => FINOTE_LINK]) ?>">
                        <p><strong><?= te('Point your phone\'s camera at this code') ?></strong><br><?= t('or type {site} in your phone\'s browser.', ['site' => '<strong>' . FINOTE_LINK . '</strong>']) ?></p>
                    </div>
                    <?= install_steps_html() ?>
                    <?php if (!$windows): ?><div class="only-browser" data-install hidden><button type="button" class="lp-btn lp-btn--sm lp-btn--glass"><?= icon('download') ?> <?= te('Install on this computer') ?></button></div><?php endif; ?>
                    <?php endif; ?>
                </div>
                <div class="lp-app__phone" aria-hidden="true"><img src="<?= asset('images/app/phone-1-' . lang() . '.webp') ?>" width="780" height="1560" alt="" loading="lazy"></div>
            </div>
        </div>
    </section>

    <section class="lp-container lp-cta-wrap" aria-labelledby="cta-title">
        <div class="lp-cta" data-reveal>
            <svg class="lp-cta__waves" viewBox="0 0 1200 320" preserveAspectRatio="none" aria-hidden="true">
                <path d="M0 210C200 120 360 300 600 210S1010 90 1200 190V320H0Z" fill="#B5D63D" fill-opacity=".28"/>
                <path d="M0 250C240 170 420 320 660 250S1040 170 1200 240V320H0Z" fill="#8FE0BC" fill-opacity=".22"/>
                <path d="M0 285C260 230 460 330 720 285S1060 235 1200 280V320H0Z" fill="#fff" fill-opacity=".16"/>
            </svg>
            <h2 id="cta-title"><?= te($signedIn ? 'Pick up where you left off' : 'Start with today\'s first rupiah') ?></h2>
            <p><?= te($signedIn ? 'Your accounts, budgets and goals are waiting for you.' : 'Setting up takes about a minute.') ?></p>
            <div class="lp-hero__ctas">
                <?php if ($signedIn): ?>
                    <a class="lp-btn lp-btn--white" href="<?= $dash ?>"><?= te('Open dashboard') ?> <?= icon('arrow-right') ?></a>
                <?php else: ?>
                    <a class="lp-btn lp-btn--white" href="<?= $signup ?>"><?= te('Create your account') ?></a>
                    <a class="lp-btn lp-btn--clear" href="<?= $login ?>"><?= te('Sign in') ?></a>
                <?php endif; ?>
            </div>
        </div>
    </section>
</main>

<footer class="lp-footer">
    <div class="lp-container lp-footer__inner">
        <?= brand_html('#top', 'brand lp-brand') ?>
        <p>© <?= e(date('Y')) ?> Finote · Team Deadliners · <a class="lp-footer__link" href="<?= url('privacy.php') ?>"><?= te('Privacy') ?></a></p>
        <?= lang_switch_html('lp-footer__lang') ?>
    </div>
</footer>

<?php render_shared_overlays(); ?>
<script src="<?= asset('js/app.js') ?>"></script>
<script src="<?= asset('js/landing.js') ?>"></script>
</body>
</html>
