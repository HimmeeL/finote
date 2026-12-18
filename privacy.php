<?php
/**
 * Privacy policy (public). Google asks for this address before "Sign in with Google" can be
 * published. Keep it true to what the code does (app/bootstrap.php, app/google.php, auth/).
 */
require __DIR__ . '/app/bootstrap.php';

auth_start('Privacy policy', ['wide' => true]);
?>
        <div>
            <h1 class="auth__title">Privacy policy</h1>
            <p class="auth__sub">Last updated 18 December 2026</p>
        </div>

        <div class="legal">
            <p>Finote is a personal finance app made as a student project by Team Deadliners. This page explains
                what Finote keeps about you and why. Finote does not sell your data, show ads, or use tracking
                or analytics.</p>

            <h2>What Finote keeps</h2>
            <ul>
                <li><strong>Your account:</strong> your name, email address and password. The password is stored
                    only as a one-way hash, so nobody can read it.</li>
                <li><strong>What you record:</strong> your accounts, transactions, transfers, categories, budgets,
                    savings goals and debts. They belong to your account and other users can't see them.</li>
                <li><strong>Sign in with Google:</strong> if you use it, Finote receives your Google account ID,
                    email address and name, and nothing else. Finote never sees your Google password and has no
                    access to your Gmail, Drive or contacts.</li>
                <li><strong>Security records:</strong> when someone tries to sign in, create an account or reset a
                    password, Finote notes the email typed, the network (IP) address and the time, to stop password
                    guessing. These notes are removed after one day.</li>
                <li><strong>Password reset:</strong> the 6-digit code is stored only as a hash and works once, for
                    10 minutes. Reset emails are sent through Gmail.</li>
            </ul>

            <h2>Cookies</h2>
            <p>One cookie keeps you signed in. A second one is set only when you tick “Remember me”; it lasts
                7 days and Finote stores only a hash of it. There are no advertising or tracking cookies.</p>

            <h2>Where your data lives</h2>
            <p>The app runs on Render and the database on Supabase, both in Singapore. Fonts come from Google
                Fonts, and the charts and icons from jsDelivr. Your browser loads those files directly, so those
                services see your network address.</p>

            <h2>Your choices</h2>
            <ul>
                <li>Download your transactions as a CSV file from <em>Settings</em>.</li>
                <li>Connect or disconnect Google in <em>Settings → Security</em>. You can also remove Finote from
                    the third-party connections in your Google Account.</li>
                <li><strong>Delete account</strong> in <em>Settings → Security</em> removes your account and
                    everything in it straight away.</li>
            </ul>

            <h2>Questions</h2>
            <p>Ask Team Deadliners, or write to the support email shown for Finote on Google's sign-in screen.</p>
        </div>

        <p class="auth__switch"><a class="fw-700" href="<?= url('index.php') ?>">Back to Finote</a></p>
<?php auth_end(false); ?>
