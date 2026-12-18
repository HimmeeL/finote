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
    ['Housing', 1500000, '#9C4A7F'],
    ['Food & drinks', 1280000, '#E2569B'],
    ['Bills', 735000, '#DDB521'],
    ['Transport', 410000, '#84B814'],
    ['Shopping', 310000, '#16A08A'],
    ['You keep', 3265000, '#1E7F5C'],
];
$income = array_sum(array_column($flows, 1));

$heat = [0, 1, 0, 2, 1, 0, 3, 1, 0, 1, 4, 0, 1, 2, 0, 1, 1, 0, 2, 3, 1, 0, 0, 1, 2, 1, 0, 1];
$steps = [
    ['user-plus', 'Create your account', 'Name, email, password. A Cash account and everyday categories are ready for you.'],
    ['pencil', 'Write down what happens', 'Add your accounts, then record income, spending and transfers as they happen.'],
    ['chart-arcs', 'See where it goes', 'Budgets, goals and reports fill themselves in from what you recorded.'],
];

html_head('Personal finance, made clear', ['styles' => ['css/landing.css']]);
?>
<body class="lp-body">
<script nonce="<?= csp_nonce() ?>">document.documentElement.classList.add('lp-js');</script>
<a class="lp-skip btn btn-primary btn-sm" href="#main">Skip to content</a>

<header class="lp-nav" id="top">
    <div class="lp-nav__pill">
        <?= brand_html('#top', 'brand lp-brand') ?>
        <nav class="lp-nav__links" aria-label="Page sections">
            <a href="#features">Features</a>
            <a href="#simulator">Simulator</a>
            <a href="#how">How it works</a>
        </nav>
        <div class="lp-nav__actions">
            <?php if ($signedIn): ?>
                <a class="lp-btn lp-btn--sm" href="<?= $dash ?>">Open dashboard</a>
            <?php else: ?>
                <a class="btn btn-ghost lp-hide-sm" href="<?= $login ?>">Sign in</a>
                <a class="lp-btn lp-btn--sm" href="<?= $signup ?>">Get started</a>
            <?php endif; ?>
            <div class="dropdown lp-show-sm">
                <button type="button" class="btn btn-ghost btn-icon" data-dropdown aria-expanded="false" aria-label="Open menu"><?= icon('menu-2') ?></button>
                <div class="dropdown__menu">
                    <a class="dropdown__item" href="#features"><?= icon('layout-grid') ?> Features</a>
                    <a class="dropdown__item" href="#simulator"><?= icon('calculator') ?> Simulator</a>
                    <a class="dropdown__item" href="#how"><?= icon('list-numbers') ?> How it works</a>
                    <?php if (!$signedIn): ?><div class="dropdown__sep"></div><a class="dropdown__item" href="<?= $login ?>"><?= icon('login-2') ?> Sign in</a><?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</header>

<main id="main" tabindex="-1">
    <section class="lp-hero">
        <div class="lp-aurora" aria-hidden="true"><i></i><i></i><i></i><i></i></div>
        <div class="lp-container lp-hero__copy">
            <h1>Know where every <span class="lp-grad">rupiah</span> goes.</h1>
            <p>Accounts, budgets, savings goals and debts in one calm place. You write it down, Finote does the math.</p>
            <div class="lp-hero__ctas">
                <?php if ($signedIn): ?>
                    <a class="lp-btn" href="<?= $dash ?>">Open dashboard <?= icon('arrow-right') ?></a>
                    <span class="text-2">Signed in as <strong><?= e($user['fullname']) ?></strong></span>
                <?php else: ?>
                    <a class="lp-btn" href="<?= $signup ?>">Get started <?= icon('arrow-right') ?></a>
                    <a class="lp-btn lp-btn--glass" href="#features">See features</a>
                <?php endif; ?>
            </div>
        </div>
        <div class="lp-container">
            <figure class="lp-flow">
                <figcaption class="lp-flow__head">
                    <span><strong>One month of money</strong><small>Sample data</small></span>
                    <span class="lp-flow__in"><small>Income</small><strong class="num"><?= e(money($income)) ?></strong></span>
                </figcaption>
                <?= flow_html($flows) ?>
            </figure>
        </div>
    </section>

    <section class="lp-section" id="features" aria-labelledby="features-title">
        <div class="lp-container">
            <div class="lp-head" data-reveal>
                <h2 id="features-title">Everything your money touches</h2>
                <p>What came in, what went out, where it sits now and what is coming next.</p>
            </div>
            <div class="lp-bento">
                <article class="lp-tile lp-tile--accounts" data-reveal>
                    <div class="lp-tile__text"><h3>All your accounts, one balance</h3><p>Bank, e-wallet, cash and investments. Every balance is worked out from its own history.</p></div>
                    <div class="lp-cards" aria-hidden="true">
                        <div class="lp-cards__c"><span>Cash</span><b class="num"><?= e(money(650000)) ?></b></div>
                        <div class="lp-cards__c"><span>GoPay</span><b class="num"><?= e(money(865000)) ?></b></div>
                        <div class="lp-cards__c"><span>BCA</span><b class="num"><?= e(money(16950000)) ?></b><i class="ti ti-building-bank"></i></div>
                    </div>
                </article>

                <article class="lp-tile lp-tile--health" data-reveal>
                    <div class="lp-gauge" aria-hidden="true">
                        <svg viewBox="0 0 200 116"><defs><linearGradient id="gg"><stop stop-color="#E89AC0"/><stop offset=".5" stop-color="#C9DE6A"/><stop offset="1" stop-color="#1E9A6B"/></linearGradient></defs>
                            <path d="M14 104a86 86 0 0 1 172 0" fill="none" stroke="#fff" stroke-opacity=".7" stroke-width="18" stroke-linecap="round"/>
                            <path class="lp-gauge__arc" pathLength="100" d="M14 104a86 86 0 0 1 172 0" fill="none" stroke="url(#gg)" stroke-width="18" stroke-linecap="round"/></svg>
                        <b>82</b>
                    </div>
                    <div class="lp-tile__text"><h3>Money health score</h3><p>Saving rate, budgets, emergency cushion and debts in one number, with a tip for each.</p></div>
                </article>

                <article class="lp-tile lp-tile--goal" data-reveal>
                    <div class="lp-ring" aria-hidden="true"><svg viewBox="0 0 120 120"><defs><linearGradient id="gr" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#16A08A"/><stop offset="1" stop-color="#B5D63D"/></linearGradient></defs><circle cx="60" cy="60" r="50"/><circle class="lp-ring__v" pathLength="100" cx="60" cy="60" r="50" stroke="url(#gr)"/></svg><i class="ti ti-device-laptop"></i></div>
                    <div class="lp-tile__text"><h3>Savings goals</h3><p>Give it a target and a date. Finote tells you how much to put aside each month.</p></div>
                </article>

                <article class="lp-tile lp-tile--budget" data-reveal>
                    <div class="lp-tile__text"><h3>Budgets that answer back</h3><p>What is spent, what is left and how much a day you can still use.</p></div>
                    <div class="lp-bars" aria-hidden="true">
                        <?php foreach ([['Food & drinks', 64], ['Transport', 82], ['Shopping', 41]] as [$nm, $p]): ?>
                            <div><span><?= e($nm) ?><b><?= $p ?>%</b></span><i><em style="--w:<?= $p ?>%"></em></i></div>
                        <?php endforeach; ?>
                    </div>
                </article>

                <article class="lp-tile lp-tile--cal" data-reveal>
                    <div class="lp-heat" aria-hidden="true"><?php foreach ($heat as $l): ?><i data-l="<?= $l ?>"></i><?php endforeach; ?></div>
                    <div class="lp-tile__text"><h3>Spending calendar</h3><p>Spot expensive days and celebrate the no-spend ones.</p></div>
                </article>

                <article class="lp-tile lp-tile--debt" data-reveal>
                    <div class="lp-tile__text"><h3>Debts and receivables</h3><p>Partial payments, due dates and what is still left, for both sides.</p></div>
                    <div class="lp-people" aria-hidden="true">
                        <div><b>R</b><span>Rani owes you<small>Due in 3 days</small></span><em class="text-income"><?= e(money(150000)) ?></em></div>
                        <div><b>D</b><span>You owe Dimas<small>2 of 3 paid</small></span><em class="text-expense"><?= e(money(200000)) ?></em></div>
                    </div>
                </article>

                <article class="lp-tile lp-tile--quick" data-reveal>
                    <div class="lp-tile__text"><h3>Add it in seconds</h3><p>One button on every page, one-tap amounts, and the N key when you are on a laptop.</p></div>
                    <div class="lp-quick" aria-hidden="true"><span class="num">Rp 25.000</span><div><i>+10 rb</i><i class="is-on">+25 rb</i><i>+50 rb</i></div></div>
                </article>
            </div>
        </div>
    </section>

    <section class="lp-section" id="simulator" aria-labelledby="sim-title">
        <div class="lp-container">
            <div class="lp-sim" data-reveal>
                <div class="lp-sim__copy">
                    <h2 id="sim-title">A little each month adds up</h2>
                    <p>Drag to see what a year of saving looks like.</p>
                    <label for="lp-range">Every month <output for="lp-range" data-sim-month><?= e(money(1000000)) ?></output></label>
                    <input class="lp-range" id="lp-range" type="range" min="100000" max="2000000" step="100000" value="1000000">
                    <p class="lp-sim__note" data-sim-note aria-live="polite">A <?= e(money(10000000)) ?> laptop in 10 months.</p>
                </div>
                <div class="lp-sim__chart">
                    <span>After 12 months</span>
                    <strong class="num" data-sim-year><?= e(money(12000000)) ?></strong>
                    <div class="lp-sim__bars" aria-hidden="true"><?php for ($i = 1; $i <= 12; $i++): ?><i data-m="<?= $i ?>" style="--h:<?= round($i / 12 * 50, 1) ?>%"></i><?php endfor; ?></div>
                </div>
            </div>
        </div>
    </section>

    <section class="lp-section" id="how" aria-labelledby="how-title">
        <div class="lp-container">
            <div class="lp-head" data-reveal>
                <h2 id="how-title">Ready in three steps</h2>
                <p>No bank connection and no spreadsheet.</p>
            </div>
            <ol class="lp-steps">
                <?php foreach ($steps as [$ico, $title, $body]): ?>
                    <li data-reveal><span class="lp-steps__dot" aria-hidden="true"><?= icon($ico) ?></span><h3><?= e($title) ?></h3><p><?= e($body) ?></p></li>
                <?php endforeach; ?>
            </ol>
        </div>
    </section>

    <section class="lp-container lp-cta-wrap" aria-labelledby="cta-title">
        <div class="lp-cta" data-reveal>
            <svg class="lp-cta__waves" viewBox="0 0 1200 320" preserveAspectRatio="none" aria-hidden="true">
                <path d="M0 210C200 120 360 300 600 210S1010 90 1200 190V320H0Z" fill="#B5D63D" fill-opacity=".28"/>
                <path d="M0 250C240 170 420 320 660 250S1040 170 1200 240V320H0Z" fill="#8FE0BC" fill-opacity=".22"/>
                <path d="M0 285C260 230 460 330 720 285S1060 235 1200 280V320H0Z" fill="#fff" fill-opacity=".16"/>
            </svg>
            <h2 id="cta-title"><?= $signedIn ? 'Pick up where you left off' : 'Start with today\'s first rupiah' ?></h2>
            <p><?= $signedIn ? 'Your accounts, budgets and goals are waiting for you.' : 'Setting up takes about a minute.' ?></p>
            <div class="lp-hero__ctas">
                <?php if ($signedIn): ?>
                    <a class="lp-btn lp-btn--white" href="<?= $dash ?>">Open dashboard <?= icon('arrow-right') ?></a>
                <?php else: ?>
                    <a class="lp-btn lp-btn--white" href="<?= $signup ?>">Create your account</a>
                    <a class="lp-btn lp-btn--clear" href="<?= $login ?>">Sign in</a>
                <?php endif; ?>
            </div>
        </div>
    </section>
</main>

<footer class="lp-footer">
    <div class="lp-container lp-footer__inner">
        <?= brand_html('#top', 'brand lp-brand') ?>
        <p>© <?= e(date('Y')) ?> Finote · Team Deadliners · <a class="lp-footer__link" href="<?= url('privacy.php') ?>">Privacy</a></p>
    </div>
</footer>

<?php render_shared_overlays(); ?>
<script src="<?= asset('js/app.js') ?>"></script>
<script src="<?= asset('js/landing.js') ?>"></script>
</body>
</html>
