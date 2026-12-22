<?php
/**
 * Finote finance core - THE single source of truth for every money figure.
 *
 * Pages never compute balances, totals or progress on their own: they call the
 * functions below, so the dashboard, accounts, budgets, savings and debts pages
 * always agree with each other.
 *
 * Sign conventions (effect on an account):
 *   transactions   income +amount | expense -amount | adjustment +amount (signed)
 *   transfers      from_account -amount | to_account +amount
 *   savings        deposit -amount (from the account) | withdraw +amount (back to it)
 *   debts          debt: principal/addition +, payment -
 *                  receivable: principal/addition -, payment +
 * Only rows dated <= $asOf (default: today) count toward a balance.
 */

declare(strict_types=1);

/**
 * Every money movement that touches an account, as one row per account effect.
 * Columns: src, ref_id, date, created_at, account_id, other_account_id, delta, kind,
 *          title, category_id, category, color, icon, goal_id, debt_id
 * Returns [sql, params]. The user id is bound once per UNION branch.
 */
function ledger_sql(int $uid): array
{
    // The first branch fixes each column's type (PostgreSQL needs typed NULLs there).
    $nullInt = sql_int('NULL');
    $sql = "
        SELECT 'tx' AS src, t.id AS ref_id, t.date, t.created_at, t.account_id, $nullInt AS other_account_id,
               CASE t.type WHEN 'income' THEN t.amount WHEN 'expense' THEN -t.amount ELSE t.amount END AS delta,
               t.type AS kind,
               COALESCE(NULLIF(t.description, ''), c.name,
                        CASE t.type WHEN 'adjustment' THEN 'Balance adjustment' ELSE 'Uncategorized' END) AS title,
               t.category_id, c.name AS category, c.color, c.icon, $nullInt AS goal_id, $nullInt AS debt_id
          FROM transactions t
          LEFT JOIN categories c ON c.id = t.category_id
         WHERE t.user_id = ?
        UNION ALL
        SELECT 'transfer', tr.id, tr.date, tr.created_at, tr.from_account_id, tr.to_account_id,
               -tr.amount, 'transfer_out', COALESCE(NULLIF(tr.description, ''), 'Transfer'),
               NULL, NULL, NULL, NULL, NULL, NULL
          FROM transfers tr WHERE tr.user_id = ?
        UNION ALL
        SELECT 'transfer', tr.id, tr.date, tr.created_at, tr.to_account_id, tr.from_account_id,
               tr.amount, 'transfer_in', COALESCE(NULLIF(tr.description, ''), 'Transfer'),
               NULL, NULL, NULL, NULL, NULL, NULL
          FROM transfers tr WHERE tr.user_id = ?
        UNION ALL
        SELECT 'saving', se.id, se.date, se.created_at, se.account_id, NULL,
               CASE se.type WHEN 'deposit' THEN -se.amount ELSE se.amount END,
               CONCAT('savings_', se.type), g.name,
               NULL, NULL, g.color, g.icon, g.id, NULL
          FROM savings_entries se
          JOIN savings_goals g ON g.id = se.goal_id
         WHERE se.user_id = ? AND se.account_id IS NOT NULL
        UNION ALL
        SELECT 'debt', de.id, de.date, de.created_at, de.account_id, NULL,
               CASE WHEN (d.type = 'debt') = (de.kind <> 'payment') THEN de.amount ELSE -de.amount END,
               CONCAT(d.type, '_', de.kind), d.person_name,
               NULL, NULL, NULL, NULL, NULL, d.id
          FROM debt_entries de
          JOIN debts d ON d.id = de.debt_id
         WHERE de.user_id = ? AND de.account_id IS NOT NULL
    ";
    return [$sql, [$uid, $uid, $uid, $uid, $uid]];
}

/** Human label for a ledger kind, in the chosen language. */
function ledger_kind_label(string $kind): string
{
    return t([
        'income'                 => 'Income',
        'expense'                => 'Expense',
        'adjustment'             => 'Balance adjustment',
        'transfer_out'           => 'Transfer out',
        'transfer_in'            => 'Transfer in',
        'savings_deposit'        => 'Moved to savings',
        'savings_withdraw'       => 'Taken from savings',
        'debt_principal'         => 'Borrowed',
        'debt_addition'          => 'Borrowed more',
        'debt_payment'           => 'Debt repayment',
        'receivable_principal'   => 'Lent out',
        'receivable_addition'    => 'Lent more',
        'receivable_payment'     => 'Repayment received',
    ][$kind] ?? ucfirst(str_replace('_', ' ', $kind)));
}

// ---------------------------------------------------------------------------
// Accounts
// ---------------------------------------------------------------------------

/** [account_id => balance] for every account of the user (archived included). */
function account_balances(int $uid, ?string $asOf = null): array
{
    $asOf = $asOf ?? today();
    [$ledger, $params] = ledger_sql($uid);
    $sql = "SELECT a.id, a.initial_balance + COALESCE(m.delta, 0) AS balance
              FROM accounts a
              LEFT JOIN (
                    SELECT account_id, SUM(delta) AS delta
                      FROM ($ledger) l
                     WHERE l.date <= ?
                     GROUP BY account_id
              ) m ON m.account_id = a.id
             WHERE a.user_id = ?";
    $out = [];
    foreach (rows($sql, array_merge($params, [$asOf, $uid])) as $r) {
        $out[(int) $r['id']] = (float) $r['balance'];
    }
    return $out;
}

/** Accounts with computed balance + type label/icon. Ordered: active first, then by name. */
function accounts_with_balance(int $uid, bool $includeArchived = false, ?string $asOf = null): array
{
    $balances = account_balances($uid, $asOf);
    $sql = 'SELECT * FROM accounts WHERE user_id = ?' . ($includeArchived ? '' : ' AND is_archived = 0')
         . ' ORDER BY is_archived, name';
    $list = rows($sql, [$uid]);
    foreach ($list as &$a) {
        $a['balance'] = $balances[(int) $a['id']] ?? (float) $a['initial_balance'];
        $a['type_label'] = t(ACCOUNT_TYPES[$a['type']]['label'] ?? 'Other');
        $a['type_icon'] = ACCOUNT_TYPES[$a['type']]['icon'] ?? 'wallet';
    }
    unset($a);
    $list = sort_by_shown_name($list, 'name', ['is_archived']);
    return $list;
}

/** Sum of all account balances (archived accounts included so nothing disappears). */
function total_balance(int $uid, ?string $asOf = null): float
{
    return array_sum(account_balances($uid, $asOf));
}

/** Balance of one account (as of today by default). */
function account_balance(int $uid, int $accountId, ?string $asOf = null): float
{
    return account_balances($uid, $asOf)[$accountId] ?? 0.0;
}

/**
 * Full history of one account, newest first, with the running balance after each row.
 * Future-dated rows are included and flagged (scheduled = true) but they never
 * change the running balance shown for "today".
 */
function account_activity(int $uid, int $accountId, int $limit = 200): array
{
    $acc = row('SELECT * FROM accounts WHERE id = ? AND user_id = ?', [$accountId, $uid]);
    if (!$acc) {
        return [];
    }
    [$ledger, $params] = ledger_sql($uid);
    $list = rows("SELECT * FROM ($ledger) l WHERE l.account_id = ? ORDER BY l.date, l.created_at, l.ref_id",
        array_merge($params, [$accountId]));
    $running = (float) $acc['initial_balance'];
    $today = today();
    foreach ($list as &$r) {
        $r['delta'] = (float) $r['delta'];
        $r['scheduled'] = $r['date'] > $today;
        $running += $r['delta'];
        $r['running'] = $running;
        $r['kind_label'] = ledger_kind_label($r['kind']);
    }
    unset($r);
    return array_slice(array_reverse($list), 0, $limit);
}

/**
 * Latest money movements across ALL accounts (newest first). A transfer appears once
 * (its outgoing side, with other_account_name = destination). Includes account_name.
 * Future-dated rows are flagged scheduled = true.
 */
function recent_activity(int $uid, int $limit = 8, bool $includeScheduled = false): array
{
    [$ledger, $params] = ledger_sql($uid);
    $sql = "SELECT l.*, a.name AS account_name, a.color AS account_color, oa.name AS other_account_name
              FROM ($ledger) l
              JOIN accounts a ON a.id = l.account_id
              LEFT JOIN accounts oa ON oa.id = l.other_account_id
             WHERE l.kind <> 'transfer_in'" . ($includeScheduled ? '' : ' AND l.date <= ?') . "
             ORDER BY l.date DESC, l.created_at DESC, l.ref_id DESC
             LIMIT " . max(1, min(200, $limit));
    if (!$includeScheduled) {
        $params[] = today();
    }
    $list = rows($sql, $params);
    $today = today();
    foreach ($list as &$r) {
        $r['delta'] = (float) $r['delta'];
        $r['scheduled'] = $r['date'] > $today;
        $r['kind_label'] = ledger_kind_label($r['kind']);
    }
    return $list;
}

/** Money in / out for one account in a period (all movement types). */
function account_flow(int $uid, int $accountId, string $from, string $to): array
{
    [$ledger, $params] = ledger_sql($uid);
    $r = row("SELECT COALESCE(SUM(CASE WHEN delta > 0 THEN delta END), 0) AS money_in,
                     COALESCE(SUM(CASE WHEN delta < 0 THEN -delta END), 0) AS money_out
                FROM ($ledger) l WHERE l.account_id = ? AND l.date BETWEEN ? AND ?",
        array_merge($params, [$accountId, $from, $to]));
    return ['in' => (float) $r['money_in'], 'out' => (float) $r['money_out']];
}

/** True when the account can be deleted outright (nothing references it). */
function account_has_history(int $accountId): bool
{
    return (bool) scalar(
        'SELECT (SELECT COUNT(*) FROM transactions WHERE account_id = ?)
              + (SELECT COUNT(*) FROM transfers WHERE from_account_id = ? OR to_account_id = ?)
              + (SELECT COUNT(*) FROM savings_entries WHERE account_id = ?)
              + (SELECT COUNT(*) FROM debt_entries WHERE account_id = ?)',
        [$accountId, $accountId, $accountId, $accountId, $accountId]
    );
}

// ---------------------------------------------------------------------------
// Income & expense (transactions of type income/expense ONLY)
// ---------------------------------------------------------------------------

/** income, expense, net, count, savings_rate (% of income kept) for a date range. */
function period_totals(int $uid, string $from, string $to, ?int $accountId = null): array
{
    $sql = "SELECT COALESCE(SUM(CASE WHEN type = 'income'  THEN amount END), 0) AS income,
                   COALESCE(SUM(CASE WHEN type = 'expense' THEN amount END), 0) AS expense,
                   COUNT(*) AS cnt
              FROM transactions
             WHERE user_id = ? AND type IN ('income','expense') AND date BETWEEN ? AND ?";
    $params = [$uid, $from, $to];
    if ($accountId) {
        $sql .= ' AND account_id = ?';
        $params[] = $accountId;
    }
    $r = row($sql, $params);
    $income = (float) $r['income'];
    $expense = (float) $r['expense'];
    return [
        'income'       => $income,
        'expense'      => $expense,
        'net'          => $income - $expense,
        'count'        => (int) $r['cnt'],
        'savings_rate' => $income > 0 ? (($income - $expense) / $income) * 100 : null,
    ];
}

function month_totals(int $uid, int $year, int $month): array
{
    [$from, $to] = month_bounds($year, $month);
    return period_totals($uid, $from, $to);
}

/** Last $months months ending at (endYear, endMonth): [{ym, label, income, expense, net}] */
function monthly_series(int $uid, int $months, int $endYear, int $endMonth): array
{
    [$sy, $sm] = shift_month($endYear, $endMonth, -($months - 1));
    [$from] = month_bounds($sy, $sm);
    [, $to] = month_bounds($endYear, $endMonth);
    $to = min($to, today()); // scheduled entries count once their date arrives
    $data = [];
    foreach (rows("SELECT " . sql_ym('date') . " AS ym,
                          SUM(CASE WHEN type = 'income' THEN amount ELSE 0 END) AS income,
                          SUM(CASE WHEN type = 'expense' THEN amount ELSE 0 END) AS expense
                     FROM transactions
                    WHERE user_id = ? AND type IN ('income','expense') AND date BETWEEN ? AND ?
                    GROUP BY " . sql_ym('date'), [$uid, $from, $to]) as $r) {
        $data[$r['ym']] = $r;
    }
    $out = [];
    for ($i = 0; $i < $months; $i++) {
        [$y, $m] = shift_month($sy, $sm, $i);
        $key = ym($y, $m);
        $inc = (float) ($data[$key]['income'] ?? 0);
        $exp = (float) ($data[$key]['expense'] ?? 0);
        $out[] = [
            'ym' => $key, 'year' => $y, 'month' => $m,
            'label' => month_name($m, true) . ($m === 1 || $i === 0 ? ' ' . substr((string) $y, 2) : ''),
            'income' => $inc, 'expense' => $exp, 'net' => $inc - $exp,
        ];
    }
    return $out;
}

/**
 * Totals per category for a type and range, biggest first, with share of the total (%).
 * Transactions without a category are grouped as "Uncategorized".
 */
function category_breakdown(int $uid, string $type, string $from, string $to, ?int $accountId = null): array
{
    $sql = "SELECT t.category_id, COALESCE(c.name, 'Uncategorized') AS name,
                   COALESCE(c.color, 'slate') AS color, COALESCE(c.icon, 'tag') AS icon,
                   SUM(t.amount) AS total, COUNT(*) AS cnt
              FROM transactions t
              LEFT JOIN categories c ON c.id = t.category_id
             WHERE t.user_id = ? AND t.type = ? AND t.date BETWEEN ? AND ?";
    $params = [$uid, $type, $from, $to];
    if ($accountId) {
        $sql .= ' AND t.account_id = ?';
        $params[] = $accountId;
    }
    $sql .= ' GROUP BY t.category_id, c.name, c.color, c.icon ORDER BY total DESC';
    $list = rows($sql, $params);
    $sum = array_sum(array_map(fn($r) => (float) $r['total'], $list));
    foreach ($list as &$r) {
        $r['total'] = (float) $r['total'];
        $r['share'] = $sum > 0 ? $r['total'] / $sum * 100 : 0;
    }
    return $list;
}

/** Expense per day in a range: [Y-m-d => amount] (days without spending are absent). */
function daily_expense(int $uid, string $from, string $to): array
{
    $out = [];
    foreach (rows("SELECT date, SUM(amount) AS total FROM transactions
                    WHERE user_id = ? AND type = 'expense' AND date BETWEEN ? AND ?
                    GROUP BY date", [$uid, $from, $to]) as $r) {
        $out[$r['date']] = (float) $r['total'];
    }
    return $out;
}

// ---------------------------------------------------------------------------
// Budgets
// ---------------------------------------------------------------------------

/**
 * Budgets of a month with what was spent, remaining, % used and a state:
 *   ok (< 75%), warning (75-100%), over (> 100%).
 * Also returns the per-day allowance left for the current month.
 */
function budget_status(int $uid, int $year, int $month): array
{
    [$from, $to] = month_bounds($year, $month);
    $list = rows("SELECT b.id, b.category_id, b.amount, c.name, c.color, c.icon,
                         COALESCE((SELECT SUM(t.amount) FROM transactions t
                                    WHERE t.user_id = b.user_id AND t.category_id = b.category_id
                                      AND t.type = 'expense' AND t.date BETWEEN ? AND ?), 0) AS spent,
                         (SELECT COUNT(*) FROM transactions t
                           WHERE t.user_id = b.user_id AND t.category_id = b.category_id
                             AND t.type = 'expense' AND t.date BETWEEN ? AND ?) AS tx_count
                    FROM budgets b
                    JOIN categories c ON c.id = b.category_id
                   WHERE b.user_id = ? AND b.year = ? AND b.month = ?
                   ORDER BY c.name", [$from, $to, $from, $to, $uid, $year, $month]);

    $daysLeft = budget_days_left($year, $month);
    foreach ($list as &$b) {
        $b['amount'] = (float) $b['amount'];
        $b['spent'] = (float) $b['spent'];
        $b['remaining'] = $b['amount'] - $b['spent'];
        $b['pct'] = $b['amount'] > 0 ? $b['spent'] / $b['amount'] * 100 : 0;
        $b['state'] = $b['pct'] > 100 ? 'over' : ($b['pct'] >= 75 ? 'warning' : 'ok');
        $b['per_day'] = ($daysLeft > 0 && $b['remaining'] > 0) ? floor($b['remaining'] / $daysLeft) : 0;
    }
    unset($b);
    return sort_by_shown_name($list);
}

/** Days left in the month including today (0 for past months, full length for future months). */
function budget_days_left(int $year, int $month): int
{
    [$from, $to] = month_bounds($year, $month);
    $t = today();
    if ($t > $to) {
        return 0;
    }
    if ($t < $from) {
        return (int) date('t', strtotime($from));
    }
    return (int) date('t', strtotime($from)) - (int) date('j') + 1;
}

/** Totals across all budgets of the month. */
function budget_totals(array $budgetStatus): array
{
    $amount = array_sum(array_column($budgetStatus, 'amount'));
    $spent = array_sum(array_column($budgetStatus, 'spent'));
    return [
        'amount'    => $amount,
        'spent'     => $spent,
        'remaining' => $amount - $spent,
        'pct'       => $amount > 0 ? $spent / $amount * 100 : 0,
        'over'      => count(array_filter($budgetStatus, fn($b) => $b['state'] === 'over')),
        'warning'   => count(array_filter($budgetStatus, fn($b) => $b['state'] === 'warning')),
    ];
}

// ---------------------------------------------------------------------------
// Savings goals
// ---------------------------------------------------------------------------

/** [goal_id => saved amount] (dated <= asOf). */
function goal_balances(int $uid, ?string $asOf = null): array
{
    $out = [];
    foreach (rows("SELECT goal_id, SUM(CASE type WHEN 'deposit' THEN amount ELSE -amount END) AS saved
                     FROM savings_entries WHERE user_id = ? AND date <= ? GROUP BY goal_id",
        [$uid, $asOf ?? today()]) as $r) {
        $out[(int) $r['goal_id']] = (float) $r['saved'];
    }
    return $out;
}

/**
 * The lowest amount a goal holds on $from or on any later date, counting its whole history
 * (scheduled, future-dated entries too). A withdrawal on $from, or deleting a deposit made on
 * $from, may take at most this much without the goal ever dropping below zero.
 */
function goal_low_point(int $uid, int $goalId, string $from): float
{
    $balance = 0.0;
    $low = null;
    foreach (rows("SELECT date, SUM(CASE type WHEN 'deposit' THEN amount ELSE -amount END) AS delta
                     FROM savings_entries WHERE user_id = ? AND goal_id = ? GROUP BY date ORDER BY date",
        [$uid, $goalId]) as $r) {
        $day = substr((string) $r['date'], 0, 10);
        if ($low === null && $day > $from) {
            $low = $balance; // what the goal holds on $from itself
        }
        $balance += (float) $r['delta'];
        if ($low !== null) {
            $low = min($low, $balance);
        }
    }
    return round($low ?? $balance, 2);
}

/**
 * Goals with: saved, pct, remaining, days_left, months_left and monthly_needed
 * (what to put aside each month to hit the target by target_date).
 */
function goals_with_progress(int $uid, ?string $status = null): array
{
    $balances = goal_balances($uid);
    $sql = 'SELECT * FROM savings_goals WHERE user_id = ?';
    $params = [$uid];
    if ($status) {
        $sql .= ' AND status = ?';
        $params[] = $status;
    }
    $sql .= ' ORDER BY ' . sql_order('status', ['active', 'completed', 'archived']) . ', (target_date IS NULL), target_date, name';
    $list = rows($sql, $params);
    foreach ($list as &$g) {
        $g = goal_progress($g, $balances[(int) $g['id']] ?? 0.0);
    }
    return $list;
}

function goal_progress(array $g, float $saved): array
{
    $target = $g['target_amount'] !== null ? (float) $g['target_amount'] : null;
    $g['saved'] = $saved;
    $g['target'] = $target;
    $g['remaining'] = $target !== null ? max(0, $target - $saved) : null;
    $g['pct'] = $target ? min(100, max(0, $saved / $target * 100)) : null;
    $g['days_left'] = $g['target_date'] ? days_until($g['target_date']) : null;
    $g['months_left'] = null;
    $g['monthly_needed'] = null;
    if ($target !== null && $g['target_date'] && $g['remaining'] > 0) {
        $months = months_between(today(), $g['target_date']);
        $g['months_left'] = $months;
        $g['monthly_needed'] = $months > 0 ? ceil($g['remaining'] / $months) : $g['remaining'];
    }
    $g['overdue'] = $g['days_left'] !== null && $g['days_left'] < 0 && ($g['remaining'] ?? 0) > 0 && $g['status'] === 'active';
    return $g;
}

/** Whole months from $from to $to, counting a partial month as one (min 0). */
function months_between(string $from, string $to): int
{
    $a = new DateTimeImmutable($from);
    $b = new DateTimeImmutable($to);
    if ($b <= $a) {
        return 0;
    }
    $d = $a->diff($b);
    $months = $d->y * 12 + $d->m + (($d->d > 0) ? 1 : 0);
    return max(1, $months);
}

function savings_total(int $uid): float
{
    return array_sum(goal_balances($uid));
}

/** Mark a goal completed when it reaches its target (and back to active if it drops below). */
function refresh_goal_status(int $uid, int $goalId): void
{
    $g = row('SELECT * FROM savings_goals WHERE id = ? AND user_id = ?', [$goalId, $uid]);
    if (!$g || $g['status'] === 'archived' || $g['target_amount'] === null) {
        return;
    }
    $saved = goal_balances($uid)[$goalId] ?? 0.0;
    $reached = $saved >= (float) $g['target_amount'];
    if ($reached && $g['status'] !== 'completed') {
        q("UPDATE savings_goals SET status = 'completed', completed_at = ? WHERE id = ? AND user_id = ?", [now_dt(), $goalId, $uid]);
    } elseif (!$reached && $g['status'] === 'completed') {
        q("UPDATE savings_goals SET status = 'active', completed_at = NULL WHERE id = ? AND user_id = ?", [$goalId, $uid]);
    }
}

// ---------------------------------------------------------------------------
// Debts & receivables
// ---------------------------------------------------------------------------

/**
 * Debts with: total (principal + additions), paid, remaining, pct_paid,
 * last_payment, days_to_due, overdue.
 */
function debts_with_balance(int $uid, ?string $type = null, ?string $status = null, ?int $debtId = null): array
{
    $sql = "SELECT d.*,
                   COALESCE(SUM(CASE WHEN e.kind <> 'payment' THEN e.amount END), 0) AS total,
                   COALESCE(SUM(CASE WHEN e.kind = 'payment' THEN e.amount END), 0) AS paid,
                   MAX(CASE WHEN e.kind = 'payment' THEN e.date END) AS last_payment,
                   MIN(CASE WHEN e.kind = 'principal' THEN e.date END) AS start_date
              FROM debts d
              LEFT JOIN debt_entries e ON e.debt_id = d.id AND e.user_id = d.user_id
             WHERE d.user_id = ?";
    $params = [$uid];
    if ($type) {
        $sql .= ' AND d.type = ?';
        $params[] = $type;
    }
    if ($status) {
        $sql .= ' AND d.status = ?';
        $params[] = $status;
    }
    if ($debtId) {
        $sql .= ' AND d.id = ?';
        $params[] = $debtId;
    }
    $sql .= ' GROUP BY d.id ORDER BY ' . sql_order('d.status', ['active', 'settled', 'cancelled']) . ', (d.due_date IS NULL), d.due_date, d.created_at DESC';
    $list = rows($sql, $params);
    foreach ($list as &$d) {
        $d['total'] = (float) $d['total'];
        $d['paid'] = (float) $d['paid'];
        $d['remaining'] = max(0, $d['total'] - $d['paid']);
        $d['pct_paid'] = $d['total'] > 0 ? min(100, $d['paid'] / $d['total'] * 100) : 0;
        $d['days_to_due'] = $d['due_date'] ? days_until($d['due_date']) : null;
        $d['overdue'] = $d['status'] === 'active' && $d['days_to_due'] !== null && $d['days_to_due'] < 0;
    }
    return $list;
}

function debt_with_balance(int $uid, int $debtId): ?array
{
    if ($debtId <= 0) {
        return null;
    }
    return debts_with_balance($uid, null, null, $debtId)[0] ?? null;
}

/** Outstanding totals: what I owe (debt) and what I'm owed (receivable). Active only. */
function debt_totals(int $uid): array
{
    $out = ['debt' => 0.0, 'receivable' => 0.0, 'debt_count' => 0, 'receivable_count' => 0, 'overdue' => 0];
    foreach (debts_with_balance($uid, null, 'active') as $d) {
        $out[$d['type']] += $d['remaining'];
        $out[$d['type'] . '_count']++;
        if ($d['overdue']) {
            $out['overdue']++;
        }
    }
    return $out;
}

/** Set status settled/active from the remaining amount (cancelled is left alone). */
function refresh_debt_status(int $uid, int $debtId): void
{
    $d = debt_with_balance($uid, $debtId);
    if (!$d || $d['status'] === 'cancelled') {
        return;
    }
    if ($d['remaining'] <= 0 && $d['total'] > 0) {
        if ($d['status'] !== 'settled') {
            q("UPDATE debts SET status = 'settled', settled_at = ? WHERE id = ? AND user_id = ?", [$d['last_payment'] ?? today(), $debtId, $uid]);
        }
    } elseif ($d['status'] === 'settled') {
        q("UPDATE debts SET status = 'active', settled_at = NULL WHERE id = ? AND user_id = ?", [$debtId, $uid]);
    }
}

// ---------------------------------------------------------------------------
// Net worth & overview
// ---------------------------------------------------------------------------

/** accounts + savings + receivables - debts. */
function net_worth(int $uid): array
{
    $accounts = total_balance($uid);
    $savings = savings_total($uid);
    $d = debt_totals($uid);
    return [
        'accounts'    => $accounts,
        'savings'     => $savings,
        'receivables' => $d['receivable'],
        'debts'       => $d['debt'],
        'assets'      => $accounts + $savings + $d['receivable'],
        'net'         => $accounts + $savings + $d['receivable'] - $d['debt'],
    ];
}

/** Future-dated transactions/transfers and debts due in the next $days days. */
function upcoming_items(int $uid, int $days = 30): array
{
    $t = today();
    $until = date('Y-m-d', strtotime("+$days days"));
    $items = [];
    foreach (rows("SELECT t.id, t.type, t.amount, t.date, COALESCE(NULLIF(t.description,''), c.name, 'Uncategorized') AS title,
                          a.name AS account
                     FROM transactions t JOIN accounts a ON a.id = t.account_id
                     LEFT JOIN categories c ON c.id = t.category_id
                    WHERE t.user_id = ? AND t.type IN ('income','expense') AND t.date > ? AND t.date <= ?
                    ORDER BY t.date", [$uid, $t, $until]) as $r) {
        $items[] = ['kind' => 'scheduled_' . $r['type'], 'date' => $r['date'], 'title' => $r['title'],
                    'amount' => (float) $r['amount'], 'meta' => $r['account'], 'link' => 'pages/transactions.php'];
    }
    foreach (debts_with_balance($uid, null, 'active') as $d) {
        if ($d['due_date'] && $d['due_date'] <= $until && $d['remaining'] > 0) {
            $items[] = ['kind' => $d['type'] . '_due', 'date' => $d['due_date'], 'title' => $d['person_name'],
                        'amount' => $d['remaining'], 'meta' => t($d['overdue'] ? 'Overdue' : 'Due'),
                        'link' => 'pages/debt-detail.php?id=' . $d['id']];
        }
    }
    usort($items, fn($a, $b) => strcmp($a['date'], $b['date']));
    return $items;
}

// ---------------------------------------------------------------------------
// Ownership, categories, defaults
// ---------------------------------------------------------------------------

/** Return the row when it belongs to the user, otherwise null. */
function owned(string $table, int $id, int $uid): ?array
{
    $allowed = ['accounts', 'categories', 'transactions', 'transfers', 'budgets',
                'savings_goals', 'savings_entries', 'debts', 'debt_entries'];
    if (!in_array($table, $allowed, true) || $id <= 0 || $id > DB_INT_MAX) {
        return null;
    }
    return row("SELECT * FROM $table WHERE id = ? AND user_id = ?", [$id, $uid]);
}

/** Id of a user's system category (created on first use), e.g. transfer fees. */
function system_category(int $uid, string $name = 'Fees & charges', string $type = 'expense'): int
{
    $id = scalar('SELECT id FROM categories WHERE user_id = ? AND type = ? AND name = ?', [$uid, $type, $name]);
    if ($id) {
        return (int) $id;
    }
    return insert_id('INSERT INTO categories (user_id, name, type, icon, color, is_system) VALUES (?, ?, ?, ?, ?, 1)',
        [$uid, $name, $type, 'receipt-tax', 'slate']);
}

// ---------------------------------------------------------------------------
// Saving an income, expense or transfer: the Transactions page and AI apps (app/mcp.php) both use
// these, so every way in follows the same rules.
// ---------------------------------------------------------------------------

/**
 * Check one entry before it is saved. $in: kind (expense | income | transfer), amount (whole rupiah,
 * or null when it couldn't be read), amount_input (what was typed, for the message), date,
 * description, account_id, category_id (income and expense), to_account_id, fee, fee_input
 * (transfer), and id (an income or expense being edited) or transfer_id (a transfer being edited).
 * Returns ['error' => message] or the entry ready for write_money_entry().
 */
function check_money_entry(int $uid, array $in): array
{
    $kind = (string) ($in['kind'] ?? '');
    $amount = $in['amount'] ?? null;
    $date = (string) ($in['date'] ?? '');
    $desc = mb_substr(trim((string) ($in['description'] ?? '')), 0, 255);
    $accountId = (int) ($in['account_id'] ?? 0);
    $id = (int) ($in['id'] ?? 0);
    $tid = (int) ($in['transfer_id'] ?? 0);
    $err = null;

    if (!in_array($kind, ['expense', 'income', 'transfer'], true)) {
        $err = t('Choose expense, income or transfer.');
    } elseif (!$amount || $amount <= 0) {
        $err = money_error($in['amount_input'] ?? '');
    } elseif (!valid_date($date)) {
        $err = t('Pick a valid date.');
    } elseif (!owned('accounts', $accountId, $uid)) {
        $err = t('Choose an account.');
    }

    $catId = null;
    $toId = 0;
    $fee = 0;
    if (!$err && $kind === 'transfer') {
        $toId = (int) ($in['to_account_id'] ?? 0);
        $fee = $in['fee'] ?? null;
        if ($fee === null && trim((string) ($in['fee_input'] ?? '')) !== '') {
            $err = money_error($in['fee_input'], 'a fee');
        } elseif (($fee ?? 0) >= $amount) {
            $err = t('The fee must be smaller than the amount transferred.');
        } elseif (!owned('accounts', $toId, $uid)) {
            $err = t('Choose the account the money goes to.');
        } elseif ($toId === $accountId) {
            $err = t('Pick two different accounts for a transfer.');
        }
    } elseif (!$err) {
        $catId = (int) ($in['category_id'] ?? 0) ?: null;
        if ($catId) {
            $cat = owned('categories', $catId, $uid);
            if (!$cat || $cat['type'] !== $kind) {
                $err = t('That category does not match the type.');
            }
        }
    }
    // The record being edited must be ours
    if (!$err && $id) {
        $old = owned('transactions', $id, $uid);
        if (!$old || $old['transfer_id'] || $old['type'] === 'adjustment') {
            $err = t('That transaction cannot be edited here.');
        }
    }
    if (!$err && $tid && !owned('transfers', $tid, $uid)) {
        $err = t('That transfer no longer exists.');
    }
    if ($err) {
        return ['error' => $err];
    }
    return ['kind' => $kind, 'amount' => (int) $amount, 'date' => $date, 'description' => $desc, 'account_id' => $accountId,
            'category_id' => $catId, 'to_account_id' => $toId, 'fee' => (int) ($fee ?? 0), 'id' => $id, 'transfer_id' => $tid];
}

/**
 * Save an entry from check_money_entry(). Call it inside db_transaction(). Returns where it was
 * saved: ['id' => the income or expense] or ['transfer_id' => the transfer], plus 'updated'.
 */
function write_money_entry(int $uid, array $e): array
{
    ['kind' => $kind, 'amount' => $amount, 'date' => $date, 'description' => $desc, 'account_id' => $accountId,
     'category_id' => $catId, 'to_account_id' => $toId, 'fee' => $fee, 'id' => $id, 'transfer_id' => $tid] = $e;
    $updated = $id || $tid;
    if ($kind === 'transfer') {
        if ($id) {
            q('DELETE FROM transactions WHERE id = ? AND user_id = ?', [$id, $uid]);
        }
        if ($tid) {
            q('UPDATE transfers SET from_account_id = ?, to_account_id = ?, amount = ?, description = ?, date = ? WHERE id = ? AND user_id = ?',
                [$accountId, $toId, $amount, $desc ?: null, $date, $tid, $uid]);
            q('DELETE FROM transactions WHERE transfer_id = ? AND user_id = ?', [$tid, $uid]);
        } else {
            $tid = insert_id('INSERT INTO transfers (user_id, from_account_id, to_account_id, amount, description, date) VALUES (?, ?, ?, ?, ?, ?)',
                [$uid, $accountId, $toId, $amount, $desc ?: null, $date]);
        }
        if ($fee > 0) {
            q("INSERT INTO transactions (user_id, account_id, category_id, transfer_id, type, amount, description, date) VALUES (?, ?, ?, ?, 'expense', ?, 'Transfer fee', ?)",
                [$uid, $accountId, system_category($uid), $tid, $fee, $date]);
        }
        return ['transfer_id' => $tid, 'updated' => $updated];
    }
    if ($tid) {
        q('DELETE FROM transfers WHERE id = ? AND user_id = ?', [$tid, $uid]);
    }
    if ($id) {
        q('UPDATE transactions SET account_id = ?, category_id = ?, type = ?, amount = ?, description = ?, date = ? WHERE id = ? AND user_id = ?',
            [$accountId, $catId, $kind, $amount, $desc ?: null, $date, $id, $uid]);
    } else {
        $id = insert_id('INSERT INTO transactions (user_id, account_id, category_id, type, amount, description, date) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$uid, $accountId, $catId, $kind, $amount, $desc ?: null, $date]);
    }
    return ['id' => $id, 'updated' => $updated];
}

/**
 * Delete an income or expense ($id), or a transfer with its fee ($tid). Returns what happened:
 * 'transfer', 'transaction', 'fee' (a transfer's fee: not deleted, the transfer owns it) or 'missing'.
 */
function delete_money_entry(int $uid, int $id, int $tid): string
{
    if ($tid && owned('transfers', $tid, $uid)) {
        q('DELETE FROM transfers WHERE id = ? AND user_id = ?', [$tid, $uid]); // fee row cascades
        return 'transfer';
    }
    if ($id && ($tx = owned('transactions', $id, $uid))) {
        if ($tx['transfer_id']) {
            return 'fee';
        }
        q('DELETE FROM transactions WHERE id = ? AND user_id = ?', [$id, $uid]);
        return 'transaction';
    }
    return 'missing';
}

/** After spending: a warning when the category's budget for that month is nearly used or over, else null. */
function budget_alert(int $uid, ?int $catId, string $date): ?string
{
    if (!$catId) {
        return null;
    }
    [$y, $m] = [(int) date('Y', strtotime($date)), (int) date('n', strtotime($date))];
    foreach (budget_status($uid, $y, $m) as $b) {
        if ((int) $b['category_id'] === $catId && $b['state'] !== 'ok') {
            return $b['state'] === 'over'
                ? t('{category} budget is over by {amount}.', ['category' => dn($b['name']), 'amount' => money(-$b['remaining'])])
                : t('{category} budget is {pct} used. {amount} left.', ['category' => dn($b['name']), 'pct' => pct($b['pct']), 'amount' => money($b['remaining'])]);
        }
    }
    return null;
}

require_once __DIR__ . '/defaults.php';

/** New users get the default categories and a Cash account. */
function seed_user_defaults(int $uid): void
{
    $stmt = db()->prepare(sql_insert_ignore('INSERT INTO categories (user_id, name, type, icon, color, is_system) VALUES (?, ?, ?, ?, ?, ?)'));
    foreach (FINOTE_DEFAULT_CATEGORIES as [$name, $type, $icon, $color]) {
        $stmt->execute([$uid, $name, $type, $icon, $color, $name === 'Fees & charges' ? 1 : 0]);
    }
    $GLOBALS['__finote_writes'] = ($GLOBALS['__finote_writes'] ?? 0) + 1; // written outside q(): drop cached reads
    q("INSERT INTO accounts (user_id, name, type, initial_balance, color) VALUES (?, 'Cash', 'cash', 0, 'green')", [$uid]);
}

/**
 * Settings -> Security -> Clear all data: removes everything this user recorded, then gives them the
 * starting categories and an empty Cash account again (seed_user_defaults), like a new account.
 * Their sign-in, profile, Google link, AI apps and preferences stay. Every DELETE names this user
 * only, entries before what they point at, in one transaction: all of it happens, or none of it.
 */
function clear_user_data(int $uid): void
{
    if ($uid <= 0) {
        throw new InvalidArgumentException('clear_user_data() needs a user id');
    }
    db_transaction(function () use ($uid): void {
        foreach (['savings_entries', 'debt_entries', 'transactions', 'transfers', 'budgets',
                  'savings_goals', 'debts', 'accounts', 'categories'] as $table) {
            q("DELETE FROM $table WHERE user_id = ?", [$uid]);
        }
        seed_user_defaults($uid);
    });
}

function categories_for(int $uid, ?string $type = null): array
{
    $sql = 'SELECT * FROM categories WHERE user_id = ?';
    $params = [$uid];
    if ($type) {
        $sql .= ' AND type = ?';
        $params[] = $type;
    }
    return sort_by_shown_name(rows($sql . ' ORDER BY type, name', $params), 'name', ['type']);
}

require_once __DIR__ . '/insights.php';
