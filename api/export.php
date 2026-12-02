<?php
/** CSV export of income/expense/adjustment transactions and transfers. ?month=YYYY-MM | ?year=YYYY | ?all=1 */
require __DIR__ . '/../app/bootstrap.php';
$user = require_login();
$uid = (int) $user['id'];

if (!empty($_GET['all'])) {
    [$from, $to, $label] = ['1970-01-01', '2100-12-31', 'all'];
} elseif (preg_match('/^\d{4}$/', (string) ($_GET['year'] ?? ''))) {
    $y = (int) $_GET['year'];
    [$from, $to, $label] = ["$y-01-01", "$y-12-31", (string) $y];
} else {
    [$y, $m] = parse_ym($_GET['month'] ?? null);
    [$from, $to] = month_bounds($y, $m);
    $label = ym($y, $m);
}

[$ledger, $params] = ledger_sql($uid);
$list = rows("SELECT l.date, l.kind, l.title, l.category, l.delta, a.name AS account, oa.name AS other_account
                FROM ($ledger) l JOIN accounts a ON a.id = l.account_id LEFT JOIN accounts oa ON oa.id = l.other_account_id
               WHERE l.kind <> 'transfer_in' AND l.date BETWEEN ? AND ?
               ORDER BY l.date, l.created_at", array_merge($params, [$from, $to]));

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="finote-' . $label . '.csv"');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF"); // BOM so Excel opens UTF-8 correctly
fputcsv($out, ['Date', 'Type', 'Description', 'Category', 'Account', 'To account', 'Amount (Rp)']);
foreach ($list as $r) {
    $safe = fn($s) => preg_match("/^[=+\-@\t\r]/", (string) $s) ? "'" . $s : $s; // no spreadsheet formulas
    fputcsv($out, [$r['date'], ledger_kind_label($r['kind']), $safe($r['title']), $safe($r['category'] ?? ''), $safe($r['account']),
                   $safe($r['other_account'] ?? ''), $r['kind'] === 'transfer_out' ? abs((float) $r['delta']) : (float) $r['delta']]);
}
fclose($out);
