<?php
/**
 * Demo account with realistic data (for testing and presenting Finote).
 *
 *   php database/seed-demo.php
 *
 * Login:  demo  (or demo@finote.test)  /  demo12345
 * Re-running deletes and rebuilds ONLY the demo account. Other users are never touched.
 * Amounts are generated relative to today, so the demo always looks current.
 *
 * Extra test accounts (same data, same password), e.g. for automated tests:
 *   php database/seed-demo.php tester1@finote.test          create / rebuild
 *   php database/seed-demo.php --delete tester1@finote.test  remove it again
 * Only addresses ending in @finote.test are accepted.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Run this from the command line.\n");
}
$_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__);
require __DIR__ . '/../app/bootstrap.php';

$args = array_slice($argv, 1);
$deleteOnly = in_array('--delete', $args, true);
$args = array_values(array_filter($args, fn($a) => $a !== '--delete'));
$email = mb_strtolower($args[0] ?? 'demo@finote.test');
if (!preg_match('/^[a-z0-9._+-]+@finote\.test$/', $email)) {
    exit("Only @finote.test addresses can be seeded or deleted.\n");
}
define('DEMO_EMAIL', $email);
const DEMO_PASSWORD = 'demo12345';

if ($deleteOnly) {
    q('DELETE FROM users WHERE email = ?', [DEMO_EMAIL]);
    exit("Deleted " . DEMO_EMAIL . "\n");
}

mt_srand(20261118);   // same "random" data every run

fx_tables_ready();   // new tables can't be made once the transaction below has started
$name = username_clean(strtok(DEMO_EMAIL, '@'));   // "demo"
define('DEMO_USERNAME', username_error($name, (int) scalar('SELECT id FROM users WHERE email = ?', [DEMO_EMAIL])) === null ? $name : '');
db_transaction(function () {
    q('DELETE FROM users WHERE email = ?', [DEMO_EMAIL]);
    q('INSERT INTO users (fullname, email, password, created_at) VALUES (?, ?, ?, ?)',
        [DEMO_EMAIL === 'demo@finote.test' ? 'Demo Student' : 'Test ' . explode('@', DEMO_EMAIL)[0], DEMO_EMAIL,
         password_hash(DEMO_PASSWORD, PASSWORD_DEFAULT), date('Y-m-d H:i:s', strtotime('-7 months'))]);
    $uid = (int) db()->lastInsertId();

    username_save($uid, DEMO_USERNAME);
    seed_user_defaults($uid);
    $cat = [];
    foreach (categories_for($uid) as $c) {
        $cat[$c['name']] = (int) $c['id'];
    }
    $cash = (int) scalar("SELECT id FROM accounts WHERE user_id = ? AND name = 'Cash'", [$uid]);
    q('UPDATE accounts SET initial_balance = 350000 WHERE id = ?', [$cash]);

    $acc = function (string $name, string $type, int $initial, string $color) use ($uid): int {
        q('INSERT INTO accounts (user_id, name, type, initial_balance, color, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$uid, $name, $type, $initial, $color, date('Y-m-d H:i:s', strtotime('-7 months'))]);
        return (int) db()->lastInsertId();
    };
    $bca = $acc('BCA', 'bank', 6500000, 'green');
    $gopay = $acc('GoPay', 'ewallet', 250000, 'teal');
    $bibit = $acc('Bibit', 'investment', 2000000, 'violet');

    $tx = function (int $account, ?string $category, string $type, int $amount, string $desc, string $date) use ($uid, $cat): void {
        q('INSERT INTO transactions (user_id, account_id, category_id, type, amount, description, date) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$uid, $account, $category ? $cat[$category] : null, $type, $amount, $desc, $date]);
    };
    $transfer = function (int $from, int $to, int $amount, string $desc, string $date) use ($uid): void {
        q('INSERT INTO transfers (user_id, from_account_id, to_account_id, amount, description, date) VALUES (?, ?, ?, ?, ?, ?)',
            [$uid, $from, $to, $amount, $desc, $date]);
    };

    $food = ['Nasi padang', 'Kopi susu', 'Bakso', 'Sate ayam', 'Mie ayam', 'Groceries Superindo', 'Martabak', 'Lunch with friends'];
    $shop = ['Kemeja', 'Sepatu', 'Shopee checkout', 'Tokopedia order', 'Skincare'];
    $today = today();

    // Six full months back + the current month up to today
    for ($i = 6; $i >= 0; $i--) {
        [$y, $m] = shift_month((int) date('Y'), (int) date('n'), -$i);
        [$from, $to] = month_bounds($y, $m);
        $day = fn(int $d) => sprintf('%04d-%02d-%02d', $y, $m, min($d, (int) date('t', strtotime($from))));
        $inPast = fn(string $d) => $d <= $today;

        if ($inPast($day(1))) {
            $tx($bca, 'Salary', 'income', 4500000 + 100000 * (6 - $i), 'Monthly allowance + part-time', $day(1));
            $tx($bca, 'Housing', 'expense', 1500000, 'Kos rent', $day(2));
            $transfer($bca, $gopay, 600000, 'Top up GoPay', $day(2));
            $transfer($bca, $cash, 300000, 'ATM withdrawal', $day(3));
            q('INSERT INTO transactions (user_id, account_id, category_id, type, amount, description, date) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$uid, $bca, $cat['Fees & charges'], 'expense', 2500, 'Transfer fee (BI-FAST)', $day(2)]);
        }
        if ($inPast($day(5))) {
            $tx($bca, 'Bills & utilities', 'expense', 350000 + mt_rand(0, 6) * 10000, 'Listrik + internet', $day(5));
        }
        if ($i % 2 === 0 && $inPast($day(12))) {
            $tx($bca, 'Freelance', 'income', 1500000 + mt_rand(0, 10) * 100000, 'Design project', $day(12));
        }
        if ($inPast($day(20))) {
            $tx($bca, 'Education', 'expense', 250000, 'Course subscription', $day(20));
        }
        for ($k = 0; $k < 14; $k++) {
            $d = $day(mt_rand(1, 28));
            if (!$inPast($d)) {
                continue;
            }
            $tx(mt_rand(0, 2) ? $gopay : $cash, 'Food & drinks', 'expense', mt_rand(2, 9) * 5000 + 10000, $food[array_rand($food)], $d);
        }
        for ($k = 0; $k < 5; $k++) {
            $d = $day(mt_rand(1, 28));
            if ($inPast($d)) {
                $tx($gopay, 'Transport', 'expense', mt_rand(3, 9) * 3000, 'Gojek', $d);
            }
        }
        $d = $day(mt_rand(8, 26));
        if ($inPast($d)) {
            $tx($bca, 'Shopping', 'expense', mt_rand(15, 60) * 10000, $shop[array_rand($shop)], $d);
        }
        $d = $day(mt_rand(10, 25));
        if ($inPast($d)) {
            $tx($gopay, 'Entertainment', 'expense', mt_rand(5, 12) * 10000, 'Bioskop', $d);
        }
    }
    // A scheduled (future) bill to show the "upcoming" state
    $tx($bca, 'Bills & utilities', 'expense', 189000, 'Phone plan (scheduled)', date('Y-m-d', strtotime('+5 days')));
    $tx($bibit, 'Investment return', 'income', 85000, 'Reksa dana return', date('Y-m-d', strtotime('-10 days')));

    // Budgets for this month and last month
    foreach ([0, -1] as $offset) {
        [$y, $m] = shift_month((int) date('Y'), (int) date('n'), $offset);
        foreach (['Food & drinks' => 1500000, 'Transport' => 300000, 'Shopping' => 400000, 'Entertainment' => 150000, 'Bills & utilities' => 450000] as $name => $amount) {
            q('INSERT INTO budgets (user_id, category_id, amount, year, month) VALUES (?, ?, ?, ?, ?)', [$uid, $cat[$name], $amount, $y, $m]);
        }
    }

    // Savings goals
    $goal = function (string $name, ?int $target, ?string $date, ?string $kept, string $icon, string $color) use ($uid): int {
        q('INSERT INTO savings_goals (user_id, name, target_amount, target_date, kept_in, icon, color) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$uid, $name, $target, $date, $kept, $icon, $color]);
        return (int) db()->lastInsertId();
    };
    $entry = function (int $goal, ?int $account, string $type, int $amount, string $date, ?string $note = null) use ($uid): void {
        q('INSERT INTO savings_entries (goal_id, user_id, account_id, type, amount, note, date) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$goal, $uid, $account, $type, $amount, $note, $date]);
    };
    $laptop = $goal('New laptop', 12000000, date('Y-m-d', strtotime('+8 months')), 'BCA savings', 'device-laptop', 'violet');
    $emergency = $goal('Emergency fund', 10000000, null, 'Deposito', 'shield-check', 'teal');
    $trip = $goal('Bali trip', 4000000, date('Y-m-d', strtotime('+3 months')), null, 'plane', 'teal');
    for ($i = 5; $i >= 0; $i--) {
        $d = date('Y-m-03', strtotime("-$i months"));
        if ($d <= $today) {
            $entry($laptop, $bca, 'deposit', 800000, $d);
            $entry($emergency, $bca, 'deposit', 500000, $d);
        }
    }
    $entry($trip, $bca, 'deposit', 1500000, date('Y-m-d', strtotime('-40 days')));
    $entry($trip, $bca, 'withdraw', 250000, date('Y-m-d', strtotime('-12 days')), 'Paid ferry deposit');

    // Debts & receivables
    $debt = function (string $type, string $person, ?string $desc, ?string $due) use ($uid): int {
        q('INSERT INTO debts (user_id, type, person_name, description, due_date) VALUES (?, ?, ?, ?, ?)', [$uid, $type, $person, $desc, $due]);
        return (int) db()->lastInsertId();
    };
    $dentry = function (int $debt, string $kind, int $amount, ?int $account, string $date, ?string $note = null) use ($uid): void {
        q('INSERT INTO debt_entries (debt_id, user_id, kind, amount, account_id, note, date) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$debt, $uid, $kind, $amount, $account, $note, $date]);
    };
    $d1 = $debt('debt', 'Kak Rina', 'Borrowed for semester fee', date('Y-m-d', strtotime('+20 days')));
    $dentry($d1, 'principal', 2000000, $bca, date('Y-m-d', strtotime('-50 days')));
    $dentry($d1, 'payment', 500000, $bca, date('Y-m-d', strtotime('-20 days')));
    $d2 = $debt('receivable', 'Budi', 'Concert ticket', date('Y-m-d', strtotime('-3 days')));
    $dentry($d2, 'principal', 750000, $gopay, date('Y-m-d', strtotime('-30 days')));
    $dentry($d2, 'payment', 250000, $gopay, date('Y-m-d', strtotime('-15 days')));
    $d3 = $debt('receivable', 'Sari', 'Lunch split', null);
    $dentry($d3, 'principal', 120000, $cash, date('Y-m-d', strtotime('-70 days')));
    $dentry($d3, 'payment', 120000, $cash, date('Y-m-d', strtotime('-60 days')));
    q("UPDATE debts SET status = 'settled', settled_at = ? WHERE id = ?", [date('Y-m-d', strtotime('-60 days')), $d3]);

    echo "Demo account ready: " . DEMO_EMAIL . " / " . DEMO_PASSWORD . "\n";
    printf("Balances: %s\n", implode(', ', array_map(fn($a) => $a['name'] . ' ' . money($a['balance']), accounts_with_balance($uid))));
    $nw = net_worth($uid);
    printf("Net worth %s (accounts %s + savings %s + receivables %s - debts %s)\n",
        money($nw['net']), money($nw['accounts']), money($nw['savings']), money($nw['receivables']), money($nw['debts']));
});
