<?php
/**
 * One-time migration: old Finote database `finote_db`  ->  new database `finote`.
 *
 *   php database/migrate-from-finote_db.php            (re-creates `finote` and copies everything)
 *
 * The old database is only READ. Re-running is safe: `finote` is rebuilt from scratch.
 *
 * What changes on the way (so the numbers become correct, not just copied):
 *  - Account balances are no longer stored; they are computed from history.
 *    If the old stored balance differs from what the history adds up to, ONE
 *    "Opening balance reconciliation" adjustment is added so the balance you saw stays the same.
 *  - Loans were recorded as income/expense ("Borrowed from X", "Lent to X", "Debt payment to X" ...).
 *    Those rows move into the debt itself (with the account they touched), so they no longer
 *    inflate income and spending reports.
 *  - Savings pool / storage / goal layers become savings goals funded from accounts.
 *  - Mirror rows of type 'transfer' (pool/savings moves) are dropped; the savings entries carry them.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Run this from the command line.\n");
}

$cfg = (require __DIR__ . '/../config/config.php')['db'];
date_default_timezone_set('Asia/Jakarta');
$today = date('Y-m-d');

$pdo = new PDO("mysql:host={$cfg['host']};port={$cfg['port']};charset=utf8mb4", $cfg['user'], $cfg['pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");

$report = [];
function say(string $s): void { echo $s, "\n"; }

// ---------------------------------------------------------------------------
// 1. Fresh schema
// ---------------------------------------------------------------------------
say('1/9  Creating database `finote` from schema.sql ...');
$schema = file_get_contents(__DIR__ . '/schema.sql');
$schema = preg_replace('/^\s*--.*$/m', '', $schema);
foreach (array_filter(array_map('trim', explode(';', $schema))) as $stmt) {
    $pdo->exec($stmt);
}

$old = fn(string $sql, array $p = []) => (function () use ($pdo, $sql, $p) { $s = $pdo->prepare($sql); $s->execute($p); return $s->fetchAll(); })();
$ins = function (string $table, array $row) use ($pdo): int {
    $cols = array_keys($row);
    $sql = "INSERT INTO finote.`$table` (`" . implode('`,`', $cols) . "`) VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ")";
    $pdo->prepare($sql)->execute(array_values($row));
    return (int) $pdo->lastInsertId();
};
$d = fn($ts) => substr((string) $ts, 0, 10);

// ---------------------------------------------------------------------------
// Helpers: palette + icons
// ---------------------------------------------------------------------------
$paletteHex = ['blue' => '3B82F6', 'sky' => '0EA5E9', 'teal' => '14B8A6', 'green' => '22C55E', 'amber' => 'F59E0B',
               'orange' => 'F97316', 'rose' => 'F43F5E', 'pink' => 'EC4899', 'violet' => '8B5CF6', 'slate' => '64748B'];
$nearest = function (?string $hex) use ($paletteHex): string {
    $hex = ltrim((string) $hex, '#');
    if (!preg_match('/^[0-9a-f]{6}$/i', $hex)) { return 'slate'; }
    [$r, $g, $b] = sscanf($hex, '%02x%02x%02x');
    $best = 'slate'; $bestD = PHP_INT_MAX;
    foreach ($paletteHex as $k => $h) {
        [$r2, $g2, $b2] = sscanf($h, '%02x%02x%02x');
        $dist = ($r - $r2) ** 2 + ($g - $g2) ** 2 + ($b - $b2) ** 2;
        if ($dist < $bestD) { $bestD = $dist; $best = $k; }
    }
    return $best;
};
// Name hints for categories that only ever had the old default violet.
$guess = function (string $name, string $type): array {
    $n = mb_strtolower($name);
    $map = [
        ['/(food|makan|drink|minum|resto|kuliner)/', 'tools-kitchen-2', 'orange'],
        ['/(transport|bus|ojek|grab|gojek|bensin|fuel|parkir)/', 'bus', 'sky'],
        ['/(shop|belanja|baju|cloth|fashion)/', 'shopping-bag', 'pink'],
        ['/(sal|gaji|salary|payroll)/', 'briefcase', 'green'],
        ['/(bonus|thr)/', 'award', 'teal'],
        ['/(angpao|imlek|gift|hadiah|kado)/', 'gift', 'rose'],
        ['/(bill|tagihan|listrik|utility|internet|pulsa)/', 'bolt', 'amber'],
        ['/(health|sehat|obat|dokter)/', 'heart-rate-monitor', 'rose'],
        ['/(edu|kuliah|school|buku|book)/', 'school', 'violet'],
        ['/(entertain|movie|film|game|hiburan)/', 'movie', 'teal'],
    ];
    foreach ($map as [$re, $icon, $color]) {
        if (preg_match($re, $n)) { return [$icon, $color]; }
    }
    return [$type === 'income' ? 'coin' : 'tag', 'slate'];
};
$iconMap = ['utensils' => 'tools-kitchen-2', 'car' => 'car', 'shopping-bag' => 'shopping-bag', 'film' => 'movie',
            'file-text' => 'receipt', 'heart' => 'heart-rate-monitor', 'book' => 'book', 'more-horizontal' => 'dots'];

// ---------------------------------------------------------------------------
// 2. Users
// ---------------------------------------------------------------------------
say('2/9  Users ...');
$users = $old('SELECT * FROM finote_db.users ORDER BY id');
foreach ($users as $u) {
    $ins('users', ['id' => $u['id'], 'fullname' => $u['fullname'], 'email' => mb_strtolower(trim($u['email'])),
                   'password' => $u['password'], 'theme' => $u['theme'] === 'dark' ? 'dark' : 'light',
                   'created_at' => $u['created_at'] ?? date('Y-m-d H:i:s')]);
}
$report[] = count($users) . ' users';

// ---------------------------------------------------------------------------
// 3. Categories (ids kept)
// ---------------------------------------------------------------------------
say('3/9  Categories ...');
$cats = $old('SELECT * FROM finote_db.budget_categories ORDER BY id');
$catCount = 0;
foreach ($cats as $c) {
    $hex = strtolower(ltrim((string) $c['color'], '#'));
    if ($hex === '8b5cf6' || $hex === '') {
        [$icon, $color] = $guess($c['name'], $c['type']);
    } else {
        $color = $nearest($hex);
        $icon = $iconMap[$c['icon']] ?? $guess($c['name'], $c['type'])[0];
    }
    try {
        $ins('categories', ['id' => $c['id'], 'user_id' => $c['user_id'], 'name' => trim($c['name']), 'type' => $c['type'],
                            'icon' => $icon, 'color' => $color, 'created_at' => $c['created_at']]);
        $catCount++;
    } catch (PDOException $e) {
        say("     ! skipped duplicate category #{$c['id']} {$c['name']}");
    }
}
$report[] = "$catCount categories";

// ---------------------------------------------------------------------------
// 4. Accounts (ids kept, balance column dropped)
// ---------------------------------------------------------------------------
say('4/9  Accounts ...');
$accTypes = [];
foreach ($old('SELECT * FROM finote_db.account_types') as $t) { $accTypes[$t['id']] = $t['name']; }
$accounts = $old('SELECT * FROM finote_db.accounts ORDER BY id');
$oldBalance = [];
foreach ($accounts as $a) {
    $tn = mb_strtolower($accTypes[$a['type_id']] ?? '');
    $type = str_contains($tn, 'bank') ? 'bank' : (str_contains($tn, 'wallet') ? 'ewallet' : (str_contains($tn, 'cash') ? 'cash'
          : (preg_match('/(invest|reksa|saham)/', $tn) ? 'investment' : 'other')));
    $color = ['bank' => 'blue', 'ewallet' => 'sky', 'cash' => 'green', 'investment' => 'violet', 'other' => 'slate'][$type];
    $ins('accounts', ['id' => $a['id'], 'user_id' => $a['user_id'], 'name' => $a['name'], 'type' => $type,
                      'initial_balance' => $a['initial_balance'] ?? 0, 'color' => $color,
                      'note' => $a['description'] ?: null, 'created_at' => $a['created_at']]);
    $oldBalance[(int) $a['id']] = (float) $a['balance'];
}
$report[] = count($accounts) . ' accounts';

// Users that never set anything up get the defaults (categories + Cash).
foreach ($users as $u) {
    $hasCats = (int) $pdo->query('SELECT COUNT(*) FROM finote.categories WHERE user_id = ' . (int) $u['id'])->fetchColumn();
    $hasAcc = (int) $pdo->query('SELECT COUNT(*) FROM finote.accounts WHERE user_id = ' . (int) $u['id'])->fetchColumn();
    if (!$hasCats && !$hasAcc) {
        require_once __DIR__ . '/../app/defaults.php';
        foreach (FINOTE_DEFAULT_CATEGORIES as [$name, $type, $icon, $color]) {
            $ins('categories', ['user_id' => $u['id'], 'name' => $name, 'type' => $type, 'icon' => $icon, 'color' => $color,
                                'is_system' => $name === 'Fees & charges' ? 1 : 0]);
        }
        $ins('accounts', ['user_id' => $u['id'], 'name' => 'Cash', 'type' => 'cash', 'initial_balance' => 0, 'color' => 'green']);
        say("     + defaults for {$u['email']}");
    }
}

// ---------------------------------------------------------------------------
// 5. Transactions (income / expense). Loan rows and transfer mirrors are set aside.
// ---------------------------------------------------------------------------
say('5/9  Transactions ...');
$loanPatterns = '/^(Borrowed from|Lent to|Debt payment to|Receivable payment from|Additional debt from|Additional lent to) (.+)$/';
$loanTx = [];          // id => row, consumed by step 6
$txCount = 0; $mirrors = 0;
foreach ($old('SELECT * FROM finote_db.transactions ORDER BY id') as $t) {
    if ($t['type'] === 'transfer') { $mirrors++; continue; }
    if ($t['category_id'] === null && preg_match($loanPatterns, (string) $t['description'])) {
        $loanTx[(int) $t['id']] = $t;
        continue;
    }
    $ins('transactions', ['id' => $t['id'], 'user_id' => $t['user_id'], 'account_id' => $t['account_id'],
                          'category_id' => $t['category_id'], 'type' => $t['type'], 'amount' => $t['amount'],
                          'description' => $t['description'] !== null ? mb_substr(trim($t['description']), 0, 255) : null,
                          'date' => $t['date'], 'created_at' => $t['created_at']]);
    $txCount++;
}
$report[] = "$txCount income/expense transactions ($mirrors transfer mirror rows dropped, " . count($loanTx) . ' loan rows moved into debts)';

/** Find and consume the old loan transaction for a debt event. */
$takeLoanTx = function (int $uid, string $prefix, string $person, float $amount, string $date) use (&$loanTx): ?array {
    $best = null; $bestGap = PHP_INT_MAX;
    foreach ($loanTx as $id => $t) {
        if ((int) $t['user_id'] !== $uid || (float) $t['amount'] !== $amount) { continue; }
        if (mb_strtolower((string) $t['description']) !== mb_strtolower("$prefix $person")) { continue; }
        $gap = abs(strtotime($t['date']) - strtotime($date));
        if ($gap < $bestGap) { $bestGap = $gap; $best = $id; }
    }
    if ($best === null || $bestGap > 40 * 86400) { return null; }
    $row = $loanTx[$best];
    unset($loanTx[$best]);
    return $row;
};

// ---------------------------------------------------------------------------
// 6. Debts & receivables
// ---------------------------------------------------------------------------
say('6/9  Debts ...');
$debtCount = 0; $debtNotes = [];
foreach ($old('SELECT * FROM finote_db.debts ORDER BY id') as $dbt) {
    $isDebt = $dbt['type'] === 'debt';
    $status = ['paid' => 'settled', 'active' => 'active', 'cancelled' => 'cancelled'][$dbt['status']] ?? 'active';
    $newId = $ins('debts', ['id' => $dbt['id'], 'user_id' => $dbt['user_id'], 'type' => $dbt['type'],
                            'person_name' => $dbt['person_name'], 'description' => $dbt['description'] ?: null,
                            'due_date' => $dbt['due_date'], 'status' => $status, 'created_at' => $dbt['created_at']]);
    $uid = (int) $dbt['user_id'];
    $person = $dbt['person_name'];
    $entries = $old('SELECT * FROM finote_db.debt_entries WHERE debt_id = ? ORDER BY date, id', [$dbt['id']]);
    $payments = $old('SELECT * FROM finote_db.debt_payments WHERE debt_id = ? ORDER BY date, id', [$dbt['id']]);
    $added = array_sum(array_map(fn($e) => (float) $e['amount'], $entries));
    $principal = (float) $dbt['amount'] - $added;
    $startDate = $d($dbt['created_at']);

    if ($principal > 0) {
        $tx = $takeLoanTx($uid, $isDebt ? 'Borrowed from' : 'Lent to', $person, $principal, $startDate);
        $ins('debt_entries', ['debt_id' => $newId, 'user_id' => $uid, 'kind' => 'principal', 'amount' => $principal,
                              'account_id' => $tx['account_id'] ?? null, 'date' => $tx['date'] ?? $startDate]);
    } elseif ($principal < 0) {
        $debtNotes[] = "debt #{$dbt['id']} ({$person}): additions exceed the total, principal set from entries only";
    }
    foreach ($entries as $e) {
        $tx = $takeLoanTx($uid, $isDebt ? 'Additional debt from' : 'Additional lent to', $person, (float) $e['amount'], $e['date']);
        $ins('debt_entries', ['debt_id' => $newId, 'user_id' => $uid, 'kind' => 'addition', 'amount' => $e['amount'],
                              'account_id' => $e['account_id'] ?? ($tx['account_id'] ?? null), 'note' => $e['note'] ?: null,
                              'date' => $e['date']]);
    }
    foreach ($payments as $p) {
        $pd = $d($p['date']);
        $tx = $takeLoanTx($uid, $isDebt ? 'Debt payment to' : 'Receivable payment from', $person, (float) $p['amount'], $pd);
        $ins('debt_entries', ['debt_id' => $newId, 'user_id' => $uid, 'kind' => 'payment', 'amount' => $p['amount'],
                              'account_id' => $tx['account_id'] ?? null, 'note' => $p['note'] ?: null, 'date' => $pd]);
    }
    // settled_at = last payment date
    if ($status === 'settled') {
        $pdo->prepare("UPDATE finote.debts SET settled_at = (SELECT MAX(date) FROM finote.debt_entries WHERE debt_id = ? AND kind = 'payment') WHERE id = ?")
            ->execute([$newId, $newId]);
    }
    // Check remaining against the old figure
    $remaining = (float) $pdo->query("SELECT COALESCE(SUM(CASE WHEN kind <> 'payment' THEN amount ELSE -amount END), 0) FROM finote.debt_entries WHERE debt_id = $newId")->fetchColumn();
    if (abs($remaining - (float) $dbt['remaining_amount']) > 0.5) {
        $debtNotes[] = "debt #{$dbt['id']} ({$person}): old remaining " . number_format((float) $dbt['remaining_amount'], 0, ',', '.')
                     . ', history adds up to ' . number_format($remaining, 0, ',', '.');
    }
    $debtCount++;
}
// Loan rows whose debt was deleted in the old app still moved real money: keep them as adjustments.
foreach ($loanTx as $t) {
    $signed = $t['type'] === 'income' ? (float) $t['amount'] : -(float) $t['amount'];
    $ins('transactions', ['user_id' => $t['user_id'], 'account_id' => $t['account_id'], 'type' => 'adjustment',
                          'amount' => $signed, 'description' => $t['description'] . ' (loan record deleted in old app)',
                          'date' => $t['date'], 'created_at' => $t['created_at']]);
    $debtNotes[] = "orphan loan row \"{$t['description']}\" kept as a balance adjustment";
}
$report[] = "$debtCount debts/receivables";

// ---------------------------------------------------------------------------
// 7. Savings: pool + storages + goals  ->  savings goals with entries
// ---------------------------------------------------------------------------
say('7/9  Savings ...');
$goalCount = 0; $savingsNotes = [];
$storages = [];
foreach ($old('SELECT * FROM finote_db.storage_types') as $s) { $storages[(int) $s['id']] = $s; }
$oldGoals = [];
foreach ($old('SELECT * FROM finote_db.savings') as $g) { $oldGoals[(int) $g['id']] = $g; }

$newGoal = function (int $uid, string $name, ?float $target, ?string $targetDate, ?string $keptIn, string $icon, string $color,
                     ?string $note, string $status, string $created) use ($ins, &$goalCount): int {
    $goalCount++;
    return $ins('savings_goals', ['user_id' => $uid, 'name' => $name, 'target_amount' => ($target && $target > 0) ? $target : null,
                                  'target_date' => $targetDate, 'kept_in' => $keptIn, 'icon' => $icon, 'color' => $color,
                                  'note' => $note, 'status' => $status, 'created_at' => $created]);
};
$entry = function (int $goalId, int $uid, string $type, float $amount, ?int $accountId, ?string $note, string $date) use ($ins): void {
    if ($amount <= 0) { return; }
    $ins('savings_entries', ['goal_id' => $goalId, 'user_id' => $uid, 'account_id' => $accountId, 'type' => $type,
                             'amount' => $amount, 'note' => $note, 'date' => $date]);
};

// Goals first (so storage moves can name them)
$goalMap = [];   // old savings id => new goal id
foreach ($oldGoals as $g) {
    $uid = (int) $g['user_id'];
    $kept = isset($storages[(int) $g['storage_type_id']]) ? $storages[(int) $g['storage_type_id']]['name'] : null;
    $status = $g['status'] === 'completed' ? 'completed' : ($g['status'] === 'cancelled' ? 'archived' : 'active');
    $goalMap[(int) $g['id']] = $newGoal($uid, $g['name'], (float) $g['target_amount'], $g['target_date'], $kept,
        preg_match('/(emergency|darurat)/i', $g['name']) ? 'shield-check' : 'pig-money', 'teal',
        $g['description'] ?: null, $status, $g['created_at']);
}
// Storages that hold money (or have history) become their own goal
$storageGoal = [];
foreach ($storages as $sid => $s) {
    $hist = (int) $pdo->query("SELECT COUNT(*) FROM finote_db.storage_history WHERE storage_type_id = $sid")->fetchColumn();
    if ((float) $s['available_cash'] > 0 || $hist > 0) {
        $storageGoal[$sid] = $newGoal((int) $s['user_id'], $s['name'], null, null, $s['name'],
            preg_match('/(darurat|emergency)/i', $s['name']) ? 'shield-check' : 'building-bank', 'sky', null, 'active', $s['created_at']);
    }
}
// Pool -> "General savings"
$poolGoal = [];
foreach ($old('SELECT * FROM finote_db.savings_pool') as $p) {
    $hist = (int) $pdo->query('SELECT COUNT(*) FROM finote_db.pool_history WHERE pool_id = ' . (int) $p['id'])->fetchColumn();
    if ((float) $p['available_cash'] > 0 || $hist > 0) {
        $poolGoal[(int) $p['id']] = ['goal' => $newGoal((int) $p['user_id'], 'General savings', null, null, null, 'pig-money', 'blue',
            'Money set aside but not assigned to a goal yet', 'active', $p['created_at']), 'uid' => (int) $p['user_id'],
            'old' => (float) $p['available_cash']];
    }
}
$goalName = function (string $type, ?int $id) use ($storages, $oldGoals): string {
    if ($type === 'storage') { return $storages[$id]['name'] ?? 'a deleted storage'; }
    if ($type === 'savings') { return $oldGoals[$id]['name'] ?? 'a deleted goal'; }
    if ($type === 'pool') { return 'General savings'; }
    return 'account';
};
foreach ($poolGoal as $pid => $pg) {
    foreach ($old('SELECT * FROM finote_db.pool_history WHERE pool_id = ? ORDER BY date, id', [$pid]) as $h) {
        $dt = $d($h['date']);
        switch ($h['type']) {
            case 'topup':        $entry($pg['goal'], $pg['uid'], 'deposit', (float) $h['amount'], $h['source_type'] === 'account' ? (int) $h['source_id'] : null, $h['note'] ?: null, $dt); break;
            case 'withdraw':     $entry($pg['goal'], $pg['uid'], 'withdraw', (float) $h['amount'], $h['destination_type'] === 'account' ? (int) $h['destination_id'] : null, $h['note'] ?: null, $dt); break;
            case 'transfer_out': $entry($pg['goal'], $pg['uid'], 'withdraw', (float) $h['amount'], null, 'Moved to ' . $goalName((string) $h['destination_type'], (int) $h['destination_id']), $dt); break;
            case 'transfer_in':  $entry($pg['goal'], $pg['uid'], 'deposit', (float) $h['amount'], null, 'Moved from ' . $goalName((string) $h['source_type'], (int) $h['source_id']), $dt); break;
        }
    }
}
foreach ($storageGoal as $sid => $gid) {
    $uid = (int) $storages[$sid]['user_id'];
    foreach ($old('SELECT * FROM finote_db.storage_history WHERE storage_type_id = ? ORDER BY date, id', [$sid]) as $h) {
        $dt = $d($h['date']);
        if ($h['type'] === 'transfer_in' || $h['type'] === 'topup') {
            $entry($gid, $uid, 'deposit', (float) $h['amount'], null, 'Moved from ' . $goalName((string) $h['source_type'], (int) $h['source_id']), $dt);
        } else {
            $entry($gid, $uid, 'withdraw', (float) $h['amount'], null, 'Moved to ' . $goalName((string) $h['destination_type'], (int) $h['destination_id']), $dt);
        }
    }
}
foreach ($oldGoals as $oid => $g) {
    $gid = $goalMap[$oid];
    $uid = (int) $g['user_id'];
    foreach ($old('SELECT * FROM finote_db.savings_history WHERE savings_id = ? ORDER BY date, id', [$oid]) as $h) {
        $dt = $d($h['date']);
        if ($h['type'] === 'topup') {
            $note = $h['source_type'] ? 'Moved from ' . $goalName((string) $h['source_type'], (int) $h['source_id']) : ($h['note'] ?: 'Opening balance');
            $entry($gid, $uid, 'deposit', (float) $h['amount'], $h['source_type'] === 'account' ? (int) $h['source_id'] : null, $note, $dt);
        } elseif ($h['destination_type'] === 'account') {
            $entry($gid, $uid, 'withdraw', (float) $h['amount'], (int) $h['destination_id'], $h['note'] ?: null, $dt);
        } else {
            $savingsNotes[] = "\"{$g['name']}\": a 'use cash / invested' mark of " . number_format((float) $h['amount'], 0, ',', '.') . ' was not a real withdrawal and is not carried over';
        }
    }
}
// Reconcile goal totals with the old figures
$checkGoal = function (int $gid, float $expected, string $label) use ($pdo, $ins, &$savingsNotes, $today): void {
    $r = $pdo->query("SELECT user_id FROM finote.savings_goals WHERE id = $gid")->fetch();
    $now = (float) $pdo->query("SELECT COALESCE(SUM(CASE type WHEN 'deposit' THEN amount ELSE -amount END), 0) FROM finote.savings_entries WHERE goal_id = $gid")->fetchColumn();
    $diff = round($expected - $now, 2);
    if (abs($diff) > 0.5) {
        $ins('savings_entries', ['goal_id' => $gid, 'user_id' => $r['user_id'], 'account_id' => null,
                                 'type' => $diff > 0 ? 'deposit' : 'withdraw', 'amount' => abs($diff),
                                 'note' => 'Migration reconciliation', 'date' => $today]);
        $savingsNotes[] = "$label: history added up to " . number_format($now, 0, ',', '.') . ', old figure ' . number_format($expected, 0, ',', '.') . ' (reconciled)';
    }
};
foreach ($oldGoals as $oid => $g) { $checkGoal($goalMap[$oid], (float) $g['current_amount'], "Goal \"{$g['name']}\""); }
foreach ($storageGoal as $sid => $gid) { $checkGoal($gid, (float) $storages[$sid]['available_cash'], "Storage \"{$storages[$sid]['name']}\""); }
foreach ($poolGoal as $pg) { $checkGoal($pg['goal'], $pg['old'], 'Savings pool'); }
$report[] = "$goalCount savings goals";

// ---------------------------------------------------------------------------
// 8. Budgets
// ---------------------------------------------------------------------------
say('8/9  Budgets ...');
$bc = 0;
foreach ($old('SELECT * FROM finote_db.budgets ORDER BY id') as $b) {
    $ins('budgets', ['user_id' => $b['user_id'], 'category_id' => $b['category_id'], 'amount' => $b['amount'],
                     'year' => $b['period_year'], 'month' => $b['period_month'], 'created_at' => $b['created_at']]);
    $bc++;
}
$report[] = "$bc budgets";

// ---------------------------------------------------------------------------
// 9. Reconcile account balances (all dates, so scheduled rows are not double counted later)
// ---------------------------------------------------------------------------
say('9/9  Reconciling account balances ...');
$accNotes = [];
foreach ($accounts as $a) {
    $id = (int) $a['id'];
    $sum = (float) $pdo->query("
        SELECT a.initial_balance
             + COALESCE((SELECT SUM(CASE type WHEN 'income' THEN amount WHEN 'expense' THEN -amount ELSE amount END) FROM finote.transactions WHERE account_id = $id), 0)
             + COALESCE((SELECT SUM(amount) FROM finote.transfers WHERE to_account_id = $id), 0)
             - COALESCE((SELECT SUM(amount) FROM finote.transfers WHERE from_account_id = $id), 0)
             + COALESCE((SELECT SUM(CASE type WHEN 'deposit' THEN -amount ELSE amount END) FROM finote.savings_entries WHERE account_id = $id), 0)
             + COALESCE((SELECT SUM(CASE WHEN (d.type = 'debt') = (e.kind <> 'payment') THEN e.amount ELSE -e.amount END)
                           FROM finote.debt_entries e JOIN finote.debts d ON d.id = e.debt_id WHERE e.account_id = $id), 0)
          FROM finote.accounts a WHERE a.id = $id")->fetchColumn();
    $diff = round($oldBalance[$id] - $sum, 2);
    if (abs($diff) > 0.5) {
        $ins('transactions', ['user_id' => $a['user_id'], 'account_id' => $id, 'type' => 'adjustment', 'amount' => $diff,
                              'description' => 'Opening balance reconciliation (old Finote balance)', 'date' => $today]);
        $accNotes[] = sprintf('%s (#%d): history adds up to Rp %s, old stored balance Rp %s -> adjustment %sRp %s',
            $a['name'], $id, number_format($sum, 0, ',', '.'), number_format($oldBalance[$id], 0, ',', '.'),
            $diff > 0 ? '+' : '-', number_format(abs($diff), 0, ',', '.'));
    } else {
        $accNotes[] = sprintf('%s (#%d): matches the old balance (Rp %s)', $a['name'], $id, number_format($oldBalance[$id], 0, ',', '.'));
    }
}

say('');
say('DONE. Migrated: ' . implode(', ', $report) . '.');
say('');
say('Account balances:');
foreach ($accNotes as $n) { say('  - ' . $n); }
if ($debtNotes) { say('Debts:'); foreach ($debtNotes as $n) { say('  - ' . $n); } }
if ($savingsNotes) { say('Savings:'); foreach ($savingsNotes as $n) { say('  - ' . $n); } }
