<?php
/**
 * Copy everything from the local MySQL database (Laragon) to Supabase.
 *
 *   php -d extension=pdo_pgsql database/migrate-to-supabase.php [--exclude=a@x.com,b@y.com]
 *
 * Reads the MySQL settings ('db') and the Supabase settings ('supabase') from
 * config/config.php (fill them in config/local.php). Creates the tables in Supabase from
 * database/supabase.sql (this REPLACES any Finote tables already there), copies every row
 * with the same ids (except users listed in --exclude and everything they own), checks the
 * row counts and money totals match, and only then commits. MySQL is only read, never changed.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit("Run this from the command line.\n");
}
if (!extension_loaded('pdo_pgsql')) {
    exit("Run with: php -d extension=pdo_pgsql database/migrate-to-supabase.php\n");
}
$cfg = require __DIR__ . '/../config/config.php';
$my = $cfg['db'];
$pg = $cfg['supabase'];
if (empty($pg['host']) || empty($pg['user']) || empty($pg['pass'])) {
    exit("Fill in SUPABASE_DB_HOST, SUPABASE_DB_USER and SUPABASE_DB_PASSWORD in config/local.php first.\n");
}
$exclude = [];
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--exclude=')) {
        $exclude = array_filter(array_map('trim', explode(',', strtolower(substr($arg, 10)))));
    }
}

$o = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$src = new PDO("mysql:host={$my['host']};port={$my['port']};dbname={$my['name']};charset=utf8mb4", $my['user'], $my['pass'], $o);
$src->exec("SET time_zone = '+07:00'");
$dst = new PDO("pgsql:host={$pg['host']};port={$pg['port']};dbname={$pg['name']};sslmode=require", $pg['user'], $pg['pass'], $o);
$dst->exec("SET TIME ZONE 'Asia/Jakarta'");
echo "Connected to MySQL and Supabase.\n";

// Users left out, and the filter that leaves out everything they own.
$skipIds = [];
if ($exclude) {
    $in = implode(',', array_fill(0, count($exclude), '?'));
    $st = $src->prepare("SELECT id, email FROM users WHERE LOWER(email) IN ($in)");
    $st->execute($exclude);
    foreach ($st->fetchAll() as $u) {
        $skipIds[] = (int) $u['id'];
        echo "  leaving out {$u['email']}\n";
    }
}
$where = static function (string $table) use ($skipIds): string {
    if (!$skipIds || $table === 'exchange_rates') {   // rates belong to nobody
        return '';
    }
    $col = $table === 'users' ? 'id' : 'user_id';
    return " WHERE $col NOT IN (" . implode(',', $skipIds) . ')';
};

$dst->exec(file_get_contents(__DIR__ . '/supabase.sql'));
echo "Tables created in Supabase.\n";

// Parents before children; transfers before transactions (transfer fees point at transfers).
$tables = ['users', 'password_resets', 'accounts', 'categories', 'transfers', 'transactions', 'budgets',
           'savings_goals', 'savings_entries', 'debts', 'debt_entries'];
foreach (['account_currency', 'foreign_amounts', 'exchange_rates'] as $t) {   // Finote makes these on first use
    if ($src->query('SHOW TABLES LIKE ' . $src->quote($t))->fetchColumn()) {
        $tables[] = $t;
    }
}
$dst->beginTransaction();
try {
    foreach ($tables as $t) {
        $rows = $src->query("SELECT * FROM $t" . $where($t) . ' ORDER BY id')->fetchAll();
        if ($rows) {
            $cols = array_keys($rows[0]);
            $stmt = $dst->prepare("INSERT INTO $t (" . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')');
            foreach ($rows as $r) {
                $stmt->execute(array_values($r));
            }
            $dst->exec("SELECT setval(pg_get_serial_sequence('$t', 'id'), (SELECT MAX(id) FROM $t))");
        }
        printf("  %-16s %6d rows\n", $t, count($rows));
    }
    // Verify before committing: same counts and the same money totals on both sides.
    $checks = ['SELECT COUNT(*) FROM %s%s' => $tables,
               'SELECT COALESCE(SUM(amount), 0) FROM %s%s' => ['transactions', 'transfers', 'budgets', 'savings_entries', 'debt_entries'],
               'SELECT COALESCE(SUM(initial_balance), 0) FROM %s%s' => ['accounts']];
    foreach ($checks as $sql => $list) {
        foreach ($list as $t) {
            $a = $src->query(sprintf($sql, $t, $where($t)))->fetchColumn();
            $b = $dst->query(sprintf($sql, $t, ''))->fetchColumn();
            if (round((float) $a, 2) !== round((float) $b, 2)) {
                throw new RuntimeException("Mismatch in $t: MySQL $a, Supabase $b");
            }
        }
    }
    $dst->commit();
} catch (Throwable $e) {
    $dst->rollBack();
    exit('Stopped, nothing was saved in Supabase: ' . $e->getMessage() . "\n");
}
echo "All rows copied and checked. Set DB_DRIVER to 'pgsql' in config/local.php to use Supabase.\n";
