<?php
/**
 * Money health score, insights and the spending heatmap.
 * Read-only: everything here is built on the functions in finance.php.
 */

declare(strict_types=1);

/** Average monthly income and expense over the last $months months (current month counted pro rata). */
function monthly_averages(int $uid, int $months = 3): array
{
    $series = monthly_series($uid, $months, (int) date('Y'), (int) date('n'));
    $inc = array_sum(array_column($series, 'income'));
    $exp = array_sum(array_column($series, 'expense'));
    $part = (int) date('j') / (int) date('t');
    $div = max(1, ($months - 1) + $part);
    return ['income' => $inc / $div, 'expense' => $exp / $div, 'income_total' => $inc, 'expense_total' => $exp];
}

/**
 * A 0-100 score from four parts, each with a short explanation and a tip:
 *   saving (30)  - share of income kept over the last 3 months (20%+ = full marks)
 *   budget (25)  - budgets this month that are still within their limit
 *   cushion (25) - months of spending covered by accounts + savings (6+ = full marks)
 *   debt (20)    - outstanding debt compared with monthly income, minus overdue items
 */
function financial_health(int $uid): array
{
    $avg = monthly_averages($uid, 3);
    $nw = net_worth($uid);
    $debts = debt_totals($uid);
    $budgets = budget_status($uid, (int) date('Y'), (int) date('n'));
    $parts = [];

    // 1. Saving rate
    $rate = $avg['income_total'] > 0 ? ($avg['income_total'] - $avg['expense_total']) / $avg['income_total'] * 100 : null;
    $parts['saving'] = [
        'label' => t('Saving rate'), 'icon' => 'pig-money', 'max' => 30,
        'points' => $rate === null ? 0 : max(0, min(30, $rate / 20 * 30)),
        'value' => $rate === null ? t('No income recorded yet') : t('{pct} of income kept (3 months)', ['pct' => pct($rate)]),
        'tip' => t($rate === null ? 'Record your income so Finote can work out how much you keep.'
            : ($rate >= 20 ? 'Great, you keep at least a fifth of what you earn.'
            : ($rate > 0 ? 'Try to keep 20% of your income. Trimming one category goes a long way.'
            : 'You spent more than you earned lately. Start with your biggest category.'))),
    ];

    // 2. Budget discipline
    if (!$budgets) {
        $pts = 10;
        $value = t('No budgets this month');
        $tip = t('Set a budget for your top 3 spending categories.');
    } else {
        $ok = count(array_filter($budgets, fn($b) => $b['state'] === 'ok'));
        $warn = count(array_filter($budgets, fn($b) => $b['state'] === 'warning'));
        $over = count($budgets) - $ok - $warn;
        $pts = 25 * ($ok + 0.5 * $warn) / count($budgets);
        $value = t('{ok} of {total} budgets on track', ['ok' => $ok, 'total' => count($budgets)]);
        $tip = $over > 0 ? tn($over, '{n} budget is over the limit. Slow down there for the rest of the month.', '{n} budgets are over the limit. Slow down there for the rest of the month.')
            : t($warn > 0 ? 'Some budgets are close to their limit. Keep an eye on them.' : 'Every budget is within its limit. Nice work.');
    }
    $parts['budget'] = ['label' => t('Budget discipline'), 'icon' => 'chart-donut', 'max' => 25, 'points' => $pts, 'value' => $value, 'tip' => $tip];

    // 3. Emergency cushion
    $liquid = max(0, $nw['accounts'] + $nw['savings']);
    $months = $avg['expense'] > 0 ? $liquid / $avg['expense'] : ($liquid > 0 ? 6.0 : 0.0);
    $parts['cushion'] = [
        'label' => t('Emergency cushion'), 'icon' => 'shield-check', 'max' => 25,
        'points' => max(0, min(25, $months / 6 * 25)),
        'value' => t('{n} months of spending covered', ['n' => number_format($months, 1, ',', '.')]),
        'tip' => t($months >= 6 ? 'You could cover half a year of spending. Well protected.'
            : ($months >= 3 ? 'Good start. Keep building towards 6 months.' : 'Aim for at least 3 months of spending set aside.')),
    ];

    // 4. Debt load
    $ratio = $avg['income'] > 0 ? $debts['debt'] / $avg['income'] : ($debts['debt'] > 0 ? 3 : 0);
    $parts['debt'] = [
        'label' => t('Debt load'), 'icon' => 'file-invoice', 'max' => 20,
        'points' => max(0, 20 - $ratio / 3 * 20 - 5 * $debts['overdue']),
        'value' => $debts['debt'] > 0 ? t('{amount} still owed', ['amount' => money($debts['debt'])]) : t('No debts'),
        'tip' => t($debts['overdue'] > 0 ? 'You have overdue items. Settle or reschedule them first.'
            : ($debts['debt'] > 0 ? 'Keep paying it down steadily.' : 'Debt-free. Keep it that way.')),
    ];

    foreach ($parts as &$p) {
        $p['pct'] = $p['points'] / $p['max'] * 100;
    }
    unset($p);
    $score = (int) round(array_sum(array_column($parts, 'points')));
    [$grade, $tone] = $score >= 80 ? ['Excellent', 'green'] : ($score >= 60 ? ['Good', 'lime'] : ($score >= 40 ? ['Fair', 'amber'] : ['Needs attention', 'rose']));
    $grade = t($grade);
    return ['score' => $score, 'grade' => $grade, 'tone' => $tone, 'parts' => $parts, 'avg' => $avg, 'cushion_months' => $months];
}

/**
 * How this month will probably end: today's total balance and what is still to come until its last day,
 * all in rupiah.
 *   now, end, days        the balance today, the estimate, and the days left after today
 *   income, spending      ['planned' => entries already written down for the coming days,
 *                          'usual' => what normally still comes on top of those]
 *   savings, other        planned moves into savings (minus: out of it); other planned changes (debts)
 *   debts                 what has to be paid back by then, overdue ones included
 *   owed                  what others should have paid by then: not counted, it may not arrive
 *   basis                 where 'usual' comes from: 'months' ($months of them: the average of the same days
 *                         in the last three months), 'days' (this month's daily average without its
 *                         largest expense, while there is no earlier month) or null (under a week of notes)
 *   spent                 everything spent this month once it is over
 */
function month_outlook(int $uid): array
{
    $today = today();
    $day = (int) date('j');
    [$y, $m] = [(int) date('Y'), (int) date('n')];
    [$from, $to] = month_bounds($y, $m);
    $days = (int) date('t') - $day;
    $so = period_totals($uid, $from, $today);

    // Already written down for the coming days (a transfer is on both sides, so it adds up to nothing)
    [$ledger, $params] = ledger_sql($uid);
    $rp = account_currencies($uid) ? 'l.rp' : 'l.delta';
    $plan = ['income' => 0.0, 'expense' => 0.0, 'savings' => 0.0, 'other' => 0.0];
    foreach (rows("SELECT l.kind, SUM($rp) AS v FROM ($ledger) l WHERE l.date > ? AND l.date <= ? AND l.src <> 'transfer'
                    GROUP BY l.kind", array_merge($params, [$today, $to])) as $r) {
        $plan[isset($plan[$r['kind']]) ? $r['kind'] : (str_starts_with($r['kind'], 'savings') ? 'savings' : 'other')] += (float) $r['v'];
    }

    // What usually still happens in these days: the same days of the last three months in which Finote was used
    $first = scalar("SELECT MIN(date) FROM transactions WHERE user_id = ? AND type IN ('income','expense')", [$uid]);
    $first = $first ? substr((string) $first, 0, 10) : null;
    $past = [];
    [$y3, $m3] = shift_month($y, $m, -3);
    foreach ($first ? rows('SELECT ' . sql_ym('date') . " AS ym,
                          SUM(CASE WHEN type = 'income' THEN amount ELSE 0 END) AS income,
                          SUM(CASE WHEN type = 'income' AND EXTRACT(DAY FROM date) > $day THEN amount ELSE 0 END) AS income_rest,
                          SUM(CASE WHEN type = 'expense' AND EXTRACT(DAY FROM date) > $day THEN amount ELSE 0 END) AS expense_rest
                     FROM transactions
                    WHERE user_id = ? AND type IN ('income','expense') AND date >= ? AND date < ?
                    GROUP BY " . sql_ym('date'), [$uid, month_bounds($y3, $m3)[0], $from]) : [] as $r) {
        $past[$r['ym']] = array_map('floatval', $r);
    }
    $sum = ['income' => 0.0, 'income_rest' => 0.0, 'expense_rest' => 0.0];
    $months = 0;
    for ($i = 1; $i <= 3 && $first && $days > 0; $i++) {
        [$py, $pm] = shift_month($y, $m, -$i);
        $length = (int) substr(month_bounds($py, $pm)[1], 8);
        if ($day >= $length || $first > sprintf('%04d-%02d-%02d', $py, $pm, $day + 1)) {
            continue;   // that month had no such days, or Finote wasn't used yet
        }
        $months++;
        foreach ($sum as $k => $v) {
            $sum[$k] = $v + ($past[ym($py, $pm)][$k] ?? 0.0);
        }
    }
    $usualIn = $usualOut = 0.0;
    $basis = null;
    if ($months) {
        $basis = 'months';
        $usualOut = $sum['expense_rest'] / $months;
        // money that already came in earlier this month doesn't come a second time
        $usualIn = min($sum['income_rest'] / $months, max(0.0, $sum['income'] / $months - $so['income']));
    } elseif ($first && ($noted = (int) round((strtotime($today) - strtotime(max($first, $from))) / 86400) + 1) >= 7) {
        $basis = 'days';
        $largest = (float) scalar("SELECT MAX(amount) FROM transactions WHERE user_id = ? AND type = 'expense' AND date BETWEEN ? AND ?", [$uid, $from, $today]);
        $usualOut = ($so['expense'] - $largest) / $noted * $days;
    }
    // planned entries are part of the usual: only what goes beyond them is added, rounded because it is a guess
    $guess = static fn (float $v): float => max(0.0, round($v, $v >= 1_000_000 ? -4 : -3));
    $income = ['planned' => $plan['income'], 'usual' => $guess($usualIn - $plan['income'])];
    $spending = ['planned' => -$plan['expense'], 'usual' => $guess($usualOut + $plan['expense'])];

    $due = ['debt' => 0.0, 'receivable' => 0.0];
    foreach (debts_with_balance($uid, null, 'active') as $d) {
        if ($d['due_date'] && $d['due_date'] <= $to) {
            $due[$d['type']] += $d['remaining'];
        }
    }
    $now = net_worth($uid)['money'];
    return [
        'now' => $now, 'days' => $days, 'to' => $to, 'income' => $income, 'spending' => $spending,
        'savings' => -$plan['savings'], 'other' => $plan['other'], 'debts' => $due['debt'], 'owed' => $due['receivable'],
        'basis' => $basis, 'months' => $months, 'spent' => $so['expense'] + array_sum($spending),
        'end' => $now + array_sum($income) - array_sum($spending) + $plan['savings'] + $plan['other'] - $due['debt'],
    ];
}

/**
 * Plain-language observations about this month.
 * Each item: [icon, tone (income|expense|warning|primary|neutral), html].
 */
function spending_insights(int $uid): array
{
    $out = [];
    $y = (int) date('Y');
    $m = (int) date('n');
    $day = (int) date('j');
    $today = today();
    [$from] = month_bounds($y, $m);
    [$py, $pm] = shift_month($y, $m, -1);
    [$pFrom] = month_bounds($py, $pm);
    $pSameDay = sprintf('%04d-%02d-%02d', $py, $pm, min($day, (int) date('t', strtotime($pFrom))));

    $now = period_totals($uid, $from, $today);
    $prevSame = period_totals($uid, $pFrom, $pSameDay);

    if ($prevSame['expense'] > 0 && $now['expense'] > 0) {
        $chg = ($now['expense'] - $prevSame['expense']) / $prevSame['expense'] * 100;
        if (abs($chg) >= 5) {
            $out[] = [$chg > 0 ? 'arrow-up-right' : 'arrow-down-right', $chg > 0 ? 'expense' : 'income',
                t($chg > 0 ? 'You have spent {pct} more than by this day last month.' : 'You have spent {pct} less than by this day last month.',
                    ['pct' => '<strong>' . e(pct(abs($chg))) . '</strong>'])];
        }
    }

    // Category that grew the most vs the same days last month
    $nowCats = [];
    foreach (category_breakdown($uid, 'expense', $from, $today) as $c) {
        $nowCats[$c['name']] = $c;
    }
    $prevCats = [];
    foreach (category_breakdown($uid, 'expense', $pFrom, $pSameDay) as $c) {
        $prevCats[$c['name']] = $c['total'];
    }
    $best = null;
    foreach ($nowCats as $name => $c) {
        $diff = $c['total'] - ($prevCats[$name] ?? 0);
        if ($best === null || $diff > $best[1]) {
            $best = [$name, $diff];
        }
    }
    if ($best && $best[1] > 50000 && $prevCats) {
        $out[] = ['alert-triangle', 'warning', t('{category} is up by {amount} compared with the same days last month.',
            ['category' => '<strong>' . e(dn($best[0])) . '</strong>', 'amount' => e(money_short($best[1]))])];
    }
    if ($nowCats) {
        $top = reset($nowCats);
        $out[] = [$top['icon'], 'neutral', t('Your biggest category is {category}, {pct} of this month\'s spending.',
            ['category' => '<strong>' . e(dn($top['name'])) . '</strong>', 'pct' => e(pct($top['share']))])];
    }

    $big = row("SELECT t.amount, COALESCE(NULLIF(t.description,''), c.name, 'Uncategorized') AS title, t.date
                  FROM transactions t LEFT JOIN categories c ON c.id = t.category_id
                 WHERE t.user_id = ? AND t.type = 'expense' AND t.date BETWEEN ? AND ?
                 ORDER BY t.amount DESC LIMIT 1", [$uid, $from, $today]);
    if ($big) {
        $out[] = ['receipt', 'neutral', t('Largest expense so far: {title} ({amount}, {date}).',
            ['title' => '<strong>' . e(dn($big['title'])) . '</strong>', 'amount' => e(money($big['amount'])), 'date' => e(fmt_date($big['date']))])];
    }

    $dow = row("SELECT " . sql_dow('date') . " AS d, SUM(amount) AS total FROM transactions
                 WHERE user_id = ? AND type = 'expense' AND date BETWEEN ? AND ?
                 GROUP BY " . sql_dow('date') . " ORDER BY total DESC LIMIT 1", [$uid, date('Y-m-d', strtotime('-90 days')), $today]);
    if ($dow) {
        $names = [1 => 'Sundays', 'Mondays', 'Tuesdays', 'Wednesdays', 'Thursdays', 'Fridays', 'Saturdays'];
        $out[] = ['calendar-stats', 'neutral', t('You tend to spend the most on {day} (last 90 days).', ['day' => '<strong>' . te($names[(int) $dow['d']]) . '</strong>'])];
    }

    if ($now['income'] > 0 && $now['net'] > 0) {
        $out[] = ['sparkles', 'income', t('So far you kept {amount} this month. Consider moving part of it to a savings goal.', ['amount' => '<strong>' . e(money_short($now['net'])) . '</strong>'])];
    }
    if (!$out) {
        $out[] = ['notes', 'neutral', te('Record a few transactions this month and Finote will start spotting patterns for you.')];
    }
    return $out;
}

/** Expense per day of a month with a 0-4 shade level per day (for the heatmap calendar). */
function month_heatmap(int $uid, int $year, int $month): array
{
    [$from, $to] = month_bounds($year, $month);
    $daily = daily_expense($uid, $from, min($to, today()));
    $max = $daily ? max($daily) : 0;
    $days = [];
    $n = (int) date('t', strtotime($from));
    for ($d = 1; $d <= $n; $d++) {
        $key = sprintf('%04d-%02d-%02d', $year, $month, $d);
        $amt = $daily[$key] ?? 0.0;
        $days[$d] = ['date' => $key, 'amount' => $amt,
                     'level' => ($amt <= 0 || $max <= 0) ? 0 : (int) min(4, max(1, ceil($amt / $max * 4)))];
    }
    return ['days' => $days, 'max' => $max, 'first_dow' => (int) date('N', strtotime($from)), 'total' => array_sum($daily),
            'active_days' => count($daily), 'no_spend_days' => count(array_filter($days, fn($x) => $x['amount'] <= 0 && $x['date'] <= today()))];
}

/** Heatmap calendar HTML (Mon-first). */
function heatmap_html(array $hm): string
{
    $h = '<div class="heatmap">';
    foreach ([1, 2, 3, 4, 5, 6, 0] as $w) {   // Monday first
        $h .= '<span class="heatmap__dow">' . DAYS_SHORT[lang()][$w] . '</span>';
    }
    for ($i = 1; $i < $hm['first_dow']; $i++) {
        $h .= '<span class="heatmap__day is-empty"></span>';
    }
    foreach ($hm['days'] as $d => $x) {
        $title = fmt_date($x['date']) . ': ' . ($x['amount'] > 0 ? money($x['amount']) : t('no spending'));
        $h .= '<span class="heatmap__day' . ($x['date'] === today() ? ' is-today' : '') . '" data-l="' . $x['level'] . '" title="' . e($title) . '">'
            . $d . ($x['amount'] > 0 ? '<span>' . e(preg_replace('/^(\d{3}),\d/', '$1', str_replace(['Rp', NBSP], '', money_short($x['amount'])))) . '</span>' : '') . '</span>';   // "250jt", not "250,2jt": the squares are small
    }
    return $h . '</div>';
}
