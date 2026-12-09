<?php
/**
 * Finote bootstrap: every page starts with
 *     require __DIR__ . '/../app/bootstrap.php';   (or '/app/bootstrap.php' from the root)
 *
 * Provides: db(), config(), url(), asset(), e(), money helpers, CSRF, flash messages,
 * auth helpers, request helpers, date helpers and the shared palette/icon lists.
 */

declare(strict_types=1);

define('FINOTE_ROOT', dirname(__DIR__));

$GLOBALS['__finote_config'] = require FINOTE_ROOT . '/config/config.php';

function config(string $key, $default = null)
{
    $value = $GLOBALS['__finote_config'];
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }
    return $value;
}

date_default_timezone_set(config('timezone', 'Asia/Jakarta'));
// Errors are logged, never shown raw: a crash shows a friendly page instead of a stack trace.
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', getenv('FINOTE_LOG') ?: FINOTE_ROOT . '/storage/error.log'); // Docker/Render: FINOTE_LOG=/dev/stderr
set_error_handler(function (int $no, string $msg, string $file, int $line): bool {
    if (!(error_reporting() & $no)) {
        return false;
    }
    if ($no & (E_DEPRECATED | E_USER_DEPRECATED)) {
        error_log("Deprecated: $msg @ $file:$line"); // a newer PHP version must not take the site down
        return true;
    }
    throw new ErrorException($msg, 0, $no, $file, $line);
});
set_exception_handler('finote_fatal');

function finote_fatal(Throwable $e): void
{
    error_log(get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $dbDown = $e instanceof FinoteDbUnavailable;
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
    while (ob_get_level()) {
        ob_end_clean();
    }
    if (!headers_sent()) {
        http_response_code($dbDown ? 503 : 500);
        header('Content-Type: text/html; charset=utf-8');
    }
    $title = $dbDown ? 'Finote can\'t reach the database' : 'Something went wrong';
    $text = $dbDown ? 'Check your internet connection, then try again. If you use Supabase, open your project once to wake it up.'
                    : 'Nothing was saved. Go back and try again.';
    $detail = config('debug') ? '<pre style="white-space:pre-wrap;font-size:12px;color:#667">' . htmlspecialchars($e->getMessage()) . '</pre>' : '';
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Finote</title>'
        . '<body style="margin:0;min-height:100vh;display:grid;place-items:center;font-family:system-ui,sans-serif;background:#F6F8F5;color:#17211C">'
        . '<div style="max-width:440px;padding:32px;background:#fff;border-radius:24px;box-shadow:0 20px 50px -30px #0f462f80;text-align:center">'
        . '<h1 style="font-size:22px;margin:0 0 8px">' . $title . '</h1><p style="color:#546159;margin:0 0 20px">' . $text . '</p>' . $detail
        . '<a href="' . htmlspecialchars(function_exists('url') ? url('pages/dashboard.php') : '/', ENT_QUOTES) . '" style="display:inline-block;padding:12px 22px;border-radius:99px;background:#1E7F5C;color:#fff;text-decoration:none;font-weight:700">Back to Finote</a></div></body>';
    exit;
}

/** The database could not be reached (offline, wrong settings, Supabase project paused). */
class FinoteDbUnavailable extends RuntimeException
{
}

/** True when the visitor uses HTTPS, also behind a hosting proxy that terminates TLS (Render). */
function is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    return config('trust_proxy') === true && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

/**
 * The visitor's IP address. Behind a trusted proxy (TRUST_PROXY=1 on Render) REMOTE_ADDR is the
 * proxy, so the address the proxy reports is used instead.
 */
function client_ip(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if (config('trust_proxy') === true) {
        $candidates = [$_SERVER['HTTP_CF_CONNECTING_IP'] ?? '', $_SERVER['HTTP_TRUE_CLIENT_IP'] ?? '',
                       trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))[0])];
        foreach ($candidates as $c) {
            if (is_string($c) && filter_var(trim($c), FILTER_VALIDATE_IP)) {
                $ip = trim($c);
                break;
            }
        }
    }
    return substr($ip, 0, 45);
}

// Files Finote loads from the jsDelivr CDN: exact versions, checked with Subresource Integrity
// (the browser refuses a file whose content changed) and allowed one by one in the CSP below.
const CDN_FONTS      = 'https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap';
const CDN_ICONS_DIR  = 'https://cdn.jsdelivr.net/npm/@tabler/icons-webfont@3.19.0/dist/';
const CDN_ICONS      = CDN_ICONS_DIR . 'tabler-icons.min.css';
const CDN_ICONS_SRI  = 'sha384-hs5SINUk7GPohxRis+rS7grpSWEbtOIJ3sRoseBKg3CDPIKpG55RfSenbvA6ALOt';
const CDN_CHARTS     = 'https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.js';
const CDN_CHARTS_SRI = 'sha384-G436+Z2nlA8+PNoeRvWdxKbvOf8E/y+lYxqht2iBwNHTQDV5CJr3+AGVj8fGZi5t';

/** A fresh random value for this response; only <script> tags that carry it may run (CSP). */
function csp_nonce(): string
{
    static $nonce = null;
    return $nonce ??= base64_encode(random_bytes(18));
}

// Security headers for every page.
if (PHP_SAPI !== 'cli' && !headers_sent()) {
    if (is_https()) {
        header('Strict-Transport-Security: max-age=15552000');
    }
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    // Scripts: only Finote's own files, Chart.js, and inline blocks carrying this response's nonce,
    // so injected markup could never run JavaScript.
    header("Content-Security-Policy: default-src 'self'; "
        . "script-src 'self' 'nonce-" . csp_nonce() . "' " . CDN_CHARTS . '; '
        . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com " . CDN_ICONS_DIR . '; '
        . "font-src 'self' data: https://fonts.gstatic.com " . CDN_ICONS_DIR . '; '
        . "img-src 'self' data:; connect-src 'self'; manifest-src 'self'; "
        . "frame-ancestors 'none'; base-uri 'self'; form-action 'self'; object-src 'none'");
}

// ---------------------------------------------------------------------------
// Session
// ---------------------------------------------------------------------------
// FINOTE_NO_SESSION: pages that never need a login (health.php) skip the session and its cookie.
if (session_status() === PHP_SESSION_NONE && PHP_SAPI !== 'cli' && !defined('FINOTE_NO_SESSION')) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('finote_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'secure'   => is_https(),
        'samesite' => 'Lax',
    ]);
    session_start();
}

// ---------------------------------------------------------------------------
// Database (PDO, prepared statements only)
// ---------------------------------------------------------------------------
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $c = db_driver() === 'pgsql' ? config('supabase') : config('db');
    $opts = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_TIMEOUT            => 10,
        PDO::ATTR_PERSISTENT         => (bool) ($c['persistent'] ?? false),
    ];
    try {
        if (db_driver() === 'pgsql') {
            if (!extension_loaded('pdo_pgsql')) {
                throw new PDOException("PHP's pdo_pgsql extension is off. Run PHP with: php -d extension=pdo_pgsql ...");
            }
            // Supabase / PostgreSQL. The password and data travel encrypted, and with verify-full
            // (the default, see config.php) the server must also prove it really is Supabase.
            $mode = (string) ($c['sslmode'] ?? 'require');
            $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=%s', $c['host'], $c['port'], $c['name'], $mode);
            if (in_array($mode, ['verify-ca', 'verify-full'], true) && !empty($c['sslrootcert'])) {
                // quoted for libpq, so a folder name with spaces still works
                $ca = str_replace(chr(92), '/', (string) $c['sslrootcert']);
                $dsn .= ";sslrootcert='" . addcslashes($ca, "'" . chr(92)) . "'";
            }
            // One round trip per query (no separate prepare step): matters when the database is far away.
            $noPrepare = defined('Pdo\Pgsql::ATTR_DISABLE_PREPARES') ? constant('Pdo\Pgsql::ATTR_DISABLE_PREPARES') : constant('PDO::PGSQL_ATTR_DISABLE_PREPARES');
            $pdo = new PDO($dsn, $c['user'], $c['pass'], $opts + [$noPrepare => true]);
            $pdo->exec("SET TIME ZONE 'Asia/Jakarta'"); // WIB for created_at defaults and date math
        } else {
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $c['host'], $c['port'], $c['name'], $c['charset'] ?? 'utf8mb4');
            $pdo = new PDO($dsn, $c['user'], $c['pass'], $opts);
            $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
            $pdo->exec("SET time_zone = '+07:00'");
        }
    } catch (PDOException $e) {
        $pdo = null;
        throw new FinoteDbUnavailable($e->getMessage(), 0, $e);
    }
    return $pdo;
}

/** 'mysql' (Laragon) or 'pgsql' (Supabase). */
function db_driver(): string
{
    return config('db_driver', 'mysql') === 'pgsql' ? 'pgsql' : 'mysql';
}

/** INSERT and return the new id (works on MySQL and PostgreSQL). */
function insert_id(string $sql, array $params = []): int
{
    if (db_driver() === 'pgsql') {
        return (int) q($sql . ' RETURNING id', $params)->fetchColumn();
    }
    q($sql, $params);
    return (int) db()->lastInsertId();
}

/** SQL for "YYYY-MM" of a date column. */
function sql_ym(string $col): string
{
    return db_driver() === 'pgsql' ? "to_char($col, 'YYYY-MM')" : "DATE_FORMAT($col, '%Y-%m')";
}

/** SQL for day of week, 1 = Sunday ... 7 = Saturday. */
function sql_dow(string $col): string
{
    return db_driver() === 'pgsql' ? "(EXTRACT(DOW FROM $col)::int + 1)" : "DAYOFWEEK($col)";
}

/** ORDER BY position of $col in a fixed list of values. */
function sql_order(string $col, array $values): string
{
    $s = 'CASE';
    foreach (array_values($values) as $i => $v) {
        $s .= ' WHEN ' . $col . " = '" . str_replace("'", "''", $v) . "' THEN " . $i;
    }
    return $s . ' ELSE ' . count($values) . ' END';
}

/** A bound parameter used as a value in a SELECT list (PostgreSQL needs its type). */
function sql_int(string $expr): string
{
    return db_driver() === 'pgsql' ? "CAST($expr AS INTEGER)" : $expr;
}

/** "INSERT IGNORE" for both databases (rows that break a unique key are skipped). */
function sql_insert_ignore(string $insert): string
{
    return db_driver() === 'pgsql' ? 'INSERT' . substr($insert, 6) . ' ON CONFLICT DO NOTHING' : 'INSERT IGNORE' . substr($insert, 6);
}

/** Lower-case "contains" pattern for LIKE ... ESCAPE '!': % and _ the user typed match literally. */
function like_param(string $s): string
{
    return '%' . strtr(mb_strtolower($s), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
}

function now_dt(): string
{
    return date('Y-m-d H:i:s');
}

/** Run a prepared statement and return it. Anything that is not a read counts as a write. */
function q(string $sql, array $params = []): PDOStatement
{
    if (!is_read_sql($sql)) {
        $GLOBALS['__finote_writes'] = ($GLOBALS['__finote_writes'] ?? 0) + 1; // invalidates rows() cache
    }
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function is_read_sql(string $sql): bool
{
    return (bool) preg_match('/^\s*(SELECT|WITH)\b/i', $sql) && !preg_match('/\bFOR\s+UPDATE\b/i', $sql);
}

/**
 * Fetch all rows. A page often asks the same question several times (balances, budgets,
 * debts...); within one request the answer is reused until anything is written.
 */
function rows(string $sql, array $params = []): array
{
    static $cache = [];
    if (!is_read_sql($sql)) {
        return q($sql, $params)->fetchAll();
    }
    $key = ($GLOBALS['__finote_writes'] ?? 0) . "\0" . $sql . "\0" . serialize($params);
    if (!array_key_exists($key, $cache)) {
        if (count($cache) > 500) {
            $cache = [];
        }
        $cache[$key] = q($sql, $params)->fetchAll();
    }
    return $cache[$key];
}

/** Fetch one row or null. */
function row(string $sql, array $params = []): ?array
{
    return rows($sql, $params)[0] ?? null;
}

/** Fetch a single value. */
function scalar(string $sql, array $params = [])
{
    $r = rows($sql, $params)[0] ?? null;
    return $r === null ? null : reset($r);
}

/** Run $fn inside a transaction; rolls back and rethrows on any error. */
function db_transaction(callable $fn)
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $result = $fn($pdo);
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

// ---------------------------------------------------------------------------
// URLs (works at the web root AND in a sub-folder such as /finote/)
// ---------------------------------------------------------------------------
function base_url(): string
{
    static $base = null;
    if ($base !== null) {
        return $base;
    }
    $root = str_replace('\\', '/', (string) realpath(FINOTE_ROOT));
    $doc  = str_replace('\\', '/', (string) realpath($_SERVER['DOCUMENT_ROOT'] ?? ''));
    $base = '/';
    if ($doc !== '' && stripos($root, $doc) === 0) {
        $rel  = trim(substr($root, strlen($doc)), '/');
        $base = $rel === '' ? '/' : '/' . $rel . '/';
    }
    return $base;
}

function url(string $path = '', array $query = []): string
{
    $u = base_url() . ltrim($path, '/');
    if ($query) {
        $u .= (str_contains($u, '?') ? '&' : '?') . http_build_query($query);
    }
    return $u;
}

function asset(string $path): string
{
    $file = FINOTE_ROOT . '/assets/' . ltrim($path, '/');
    $v = is_file($file) ? (string) filemtime($file) : '1';
    return url('assets/' . ltrim($path, '/')) . '?v=' . $v;
}

function redirect(string $path, array $query = []): never
{
    $target = preg_match('#^https?://#', $path) ? $path : url($path, $query);
    header('Location: ' . $target);
    exit;
}

/** Redirect back to the page the form came from (same-origin only). */
function redirect_back(string $fallback = 'pages/dashboard.php'): never
{
    $ref = $_SERVER['HTTP_REFERER'] ?? '';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($ref !== '' && parse_url($ref, PHP_URL_HOST) === parse_url('http://' . $host, PHP_URL_HOST)) {
        header('Location: ' . $ref);
        exit;
    }
    redirect($fallback);
}

// ---------------------------------------------------------------------------
// Output helpers
// ---------------------------------------------------------------------------
function e($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/** JSON for embedding in an HTML attribute (data-fill='...'). */
function attr_json($data): string
{
    return e(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/**
 * JSON for an inline <script> block: < > & ' and " are written as \u escapes, so text such as
 * "</script>" or "<!--" in a user's category name can never end or confuse the script tag.
 */
function js_json($data): string
{
    return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS
        | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: 'null';
}

// ---------------------------------------------------------------------------
// Money (Indonesian Rupiah, whole rupiah)
// ---------------------------------------------------------------------------

/** "Rp 1.234.567"  /  money(-5000) => "-Rp 5.000"  /  money(5000, true) => "+Rp 5.000" */
function money($amount, bool $withSign = false): string
{
    $n = (float) $amount;
    $n = round($n);
    $abs = number_format(abs($n), 0, ',', '.');
    if ($n < 0) {
        return '-Rp ' . $abs;
    }
    return ($withSign && $n > 0 ? '+' : '') . 'Rp ' . $abs;
}

/** Compact form for charts and small tiles: Rp 1,5 jt / Rp 250 rb / Rp 2,1 M */
function money_short($amount): string
{
    $n = (float) $amount;
    $sign = $n < 0 ? '-' : '';
    $a = abs($n);
    if ($a >= 1_000_000_000_000) {
        $s = rtrim(rtrim(number_format($a / 1_000_000_000_000, 1, ',', '.'), '0'), ',') . ' T';
    } elseif ($a >= 1_000_000_000) {
        $s = rtrim(rtrim(number_format($a / 1_000_000_000, 1, ',', '.'), '0'), ',') . ' M';
    } elseif ($a >= 1_000_000) {
        $s = rtrim(rtrim(number_format($a / 1_000_000, 1, ',', '.'), '0'), ',') . ' jt';
    } elseif ($a >= 1_000) {
        $s = rtrim(rtrim(number_format($a / 1_000, 1, ',', '.'), '0'), ',') . ' rb';
    } else {
        $s = number_format($a, 0, ',', '.');
    }
    return $sign . 'Rp ' . $s;
}

/** Number with thousand dots, no "Rp" (for prefilling money inputs). */
function money_plain($amount): string
{
    return number_format(round(abs((float) $amount)), 0, ',', '.');
}

/**
 * Parse a user-entered amount ("Rp 1.250.000", "1250000") into whole rupiah.
 * Returns null when empty/invalid or above MONEY_MAX.
 */
const MONEY_MAX = 999999999999; // Rp 999.999.999.999

function parse_money($input): ?int
{
    if ($input === null || is_array($input)) {
        return null;
    }
    $digits = ltrim((string) preg_replace('/\D+/', '', (string) $input), '0');
    if ($digits === '') {
        return preg_match('/\d/', (string) $input) ? 0 : null;
    }
    if (strlen($digits) > 12) {
        return null;
    }
    return (int) $digits;
}

/** Message for an amount field that failed parse_money(). */
function money_error($input, string $what = 'an amount'): string
{
    return preg_replace('/\D+/', '', (string) (is_array($input) ? '' : $input)) !== '' && parse_money($input) === null
        ? 'That number is too large. The most Finote can store is ' . money(MONEY_MAX) . '.'
        : 'Enter ' . $what . ' greater than zero.';
}

/** Percentage with one decimal where useful: 12,5% / 100% */
function pct($value, int $decimals = 0): string
{
    return number_format((float) $value, $decimals, ',', '.') . '%';
}

// ---------------------------------------------------------------------------
// Dates
// ---------------------------------------------------------------------------
function today(): string
{
    return date('Y-m-d');
}

function valid_date($s): bool
{
    if (!is_string($s) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
        return false;
    }
    [$y, $m, $d] = array_map('intval', explode('-', $s));
    return checkdate($m, $d, $y) && $y >= 1970 && $y <= 2100;
}

/** 16 Dec 2025 */
function fmt_date(?string $date): string
{
    if (!$date) {
        return '-';
    }
    $t = strtotime($date);
    return $t ? date('j M Y', $t) : '-';
}

/** Today / Yesterday / Tomorrow / Mon, 16 Dec 2025 */
function fmt_day(string $date): string
{
    $d = date('Y-m-d', strtotime($date));
    if ($d === today()) {
        return 'Today';
    }
    if ($d === date('Y-m-d', strtotime('-1 day'))) {
        return 'Yesterday';
    }
    if ($d === date('Y-m-d', strtotime('+1 day'))) {
        return 'Tomorrow';
    }
    return date('D, j M Y', strtotime($d));
}

function month_name(int $month, bool $short = false): string
{
    return date($short ? 'M' : 'F', mktime(0, 0, 0, $month, 1, 2000));
}

/** Parse ?month=YYYY-MM (defaults to the current month). Returns [year, month]. */
function parse_ym(?string $ym): array
{
    if (is_string($ym) && preg_match('/^(\d{4})-(\d{2})$/', $ym, $m)) {
        $y = (int) $m[1];
        $mo = (int) $m[2];
        if ($y >= 1970 && $y <= 2100 && $mo >= 1 && $mo <= 12) {
            return [$y, $mo];
        }
    }
    return [(int) date('Y'), (int) date('n')];
}

function ym(int $year, int $month): string
{
    return sprintf('%04d-%02d', $year, $month);
}

/** [first day, last day] of a month as Y-m-d strings. */
function month_bounds(int $year, int $month): array
{
    $first = sprintf('%04d-%02d-01', $year, $month);
    return [$first, date('Y-m-t', strtotime($first))];
}

function shift_month(int $year, int $month, int $delta): array
{
    $t = mktime(0, 0, 0, $month + $delta, 1, $year);
    return [(int) date('Y', $t), (int) date('n', $t)];
}

/** Whole days from today until $date (negative = past). */
function days_until(string $date): int
{
    $a = new DateTimeImmutable(today());
    $b = new DateTimeImmutable(date('Y-m-d', strtotime($date)));
    return (int) $a->diff($b)->format('%r%a');
}

// ---------------------------------------------------------------------------
// Requests, CSRF, flash messages
// ---------------------------------------------------------------------------
function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function input(string $key, $default = '')
{
    $v = $_POST[$key] ?? $_GET[$key] ?? $default;
    return is_string($v) ? trim($v) : (is_array($v) ? $default : $v);
}

/** Largest id the database can hold: INTEGER on Postgres (Supabase), so the same limit is used everywhere. */
const DB_INT_MAX = 2147483647;

/**
 * A row id from the request: a whole number from 1 to DB_INT_MAX, otherwise 0 (meaning none / not found).
 * A plain (int) cast would read "5abc" as 5 and pass numbers too big for Postgres, which then errors.
 */
function input_id(string $key): int
{
    $v = input($key, '');
    $v = is_int($v) ? (string) $v : $v;
    if (!is_string($v) || !preg_match('/^[0-9]{1,10}$/', $v)) {
        return 0;
    }
    $n = (int) $v;
    return $n <= DB_INT_MAX ? $n : 0;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

/** Call at the top of every POST handler. */
function verify_csrf(): void
{
    $sent = $_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        http_response_code(419);
        flash('error', 'Your session expired. Try again.');
        redirect_back();
    }
}

/** type: success | error | info | warning */
function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function take_flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

/** Keep submitted values so a form can be re-filled after a validation error. */
function remember_old(array $data): void
{
    $_SESSION['old'] = $data;
}

function old(string $key, $default = '')
{
    return $_SESSION['old'][$key] ?? $default;
}

function clear_old(): void
{
    unset($_SESSION['old']);
}

// ---------------------------------------------------------------------------
// Auth
// ---------------------------------------------------------------------------
const SESSION_IDLE = 7200;   // signed out after 2 hours without activity
const SESSION_MAX  = 43200;  // and 12 hours after signing in, whatever happens

/**
 * Ties a signed-in session to this database and to the user's current password: changing or
 * resetting the password signs out every other device, and a session made by another copy of
 * Finote (e.g. a test server on the same computer) is never accepted here.
 */
function session_fingerprint(int $userId, string $passwordHash): string
{
    $c = (array) config(db_driver() === 'pgsql' ? 'supabase' : 'db', []);
    return hash('sha256', implode('|', [db_driver(), $c['host'] ?? '', $c['port'] ?? '', $c['name'] ?? '',
        $c['user'] ?? '', $userId, $passwordHash]));
}

function current_user(): ?array
{
    static $user = false;
    if ($user !== false) {
        return $user;
    }
    $user = null;
    $id = (int) ($_SESSION['user_id'] ?? 0);
    if ($id > 0) {
        $now = time();
        $row = row('SELECT id, fullname, email, theme, created_at, last_login_at, password FROM users WHERE id = ?', [$id]);
        $live = $now - (int) ($_SESSION['seen_at'] ?? 0) <= SESSION_IDLE
             && $now - (int) ($_SESSION['login_at'] ?? 0) <= SESSION_MAX;
        if ($row && $live && hash_equals(session_fingerprint($id, (string) $row['password']), (string) ($_SESSION['auth_fp'] ?? ''))) {
            unset($row['password']);
            $user = $row;
            if ($now - (int) $_SESSION['seen_at'] >= 60) {
                $_SESSION['seen_at'] = $now;
            }
        }
    }
    if (!$user) {
        unset($_SESSION['user_id'], $_SESSION['auth_fp'], $_SESSION['login_at'], $_SESSION['seen_at']);
    }
    return $user;
}

/** After a password change: keep this session signed in (every other one is signed out). */
function refresh_session_auth(int $userId): void
{
    session_regenerate_id(true);
    $_SESSION['auth_fp'] = session_fingerprint($userId, (string) scalar('SELECT password FROM users WHERE id = ?', [$userId]));
    $_SESSION['seen_at'] = time();
}

function uid(): int
{
    return (int) (current_user()['id'] ?? 0);
}

function require_login(): array
{
    $u = current_user();
    if (!$u) {
        flash('info', 'Sign in to continue.');
        redirect('auth/login.php');
    }
    return $u;
}

function guest_only(): void
{
    if (current_user()) {
        redirect('pages/dashboard.php');
    }
}

function login_user(array $user): void
{
    session_regenerate_id(true);
    $id = (int) $user['id'];
    unset($_SESSION['csrf']); // a new CSRF token for the signed-in session
    $_SESSION['user_id'] = $id;
    $_SESSION['auth_fp'] = session_fingerprint($id, (string) scalar('SELECT password FROM users WHERE id = ?', [$id]));
    $_SESSION['login_at'] = $_SESSION['seen_at'] = time();
    q('UPDATE users SET last_login_at = ? WHERE id = ?', [now_dt(), $id]);
}

function logout_user(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'] ?? '', $p['secure'], $p['httponly']);
    }
    session_destroy();
}

function initials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $s = '';
    foreach (array_slice($parts, 0, 2) as $p) {
        $s .= mb_strtoupper(mb_substr($p, 0, 1));
    }
    return $s !== '' ? $s : 'U';
}

function greeting(): string
{
    $h = (int) date('G');
    return $h < 11 ? 'Good morning' : ($h < 15 ? 'Good afternoon' : ($h < 19 ? 'Good evening' : 'Good night'));
}

// ---------------------------------------------------------------------------
// Shared palette and icon sets (keys only; app.css owns the actual colors)
// ---------------------------------------------------------------------------
const PALETTE = [
    'orange' => 'Plum',
    'amber'  => 'Sunflower',
    'lime'   => 'Lime',
    'green'  => 'Leaf',
    'teal'   => 'Mint',
    'rose'   => 'Rose',
    'pink'   => 'Pink',
    'violet' => 'Grape',
    'brown'  => 'Mauve',
    'slate'  => 'Stone',
];

/** Old colour keys from earlier versions (the palette has no blue any more). */
const PALETTE_LEGACY = ['blue' => 'violet', 'sky' => 'teal'];

/** Hex for each palette key - used ONLY where CSS can't reach (Chart.js canvases). */
const PALETTE_HEX = [
    'orange' => '#9C4A7F',
    'amber'  => '#DDB521',
    'lime'   => '#84B814',
    'green'  => '#2FA35A',
    'teal'   => '#16A08A',
    'rose'   => '#E5484D',
    'pink'   => '#E2569B',
    'violet' => '#9061D8',
    'brown'  => '#A97590',
    'slate'  => '#8A7F76',
];

function palette_key(?string $key, string $fallback = 'slate'): string
{
    $key = PALETTE_LEGACY[$key] ?? $key;
    return isset(PALETTE[$key]) ? $key : $fallback;
}

function palette_hex(?string $key): string
{
    return PALETTE_HEX[palette_key($key)];
}

const ACCOUNT_TYPES = [
    'bank'       => ['label' => 'Bank',       'icon' => 'building-bank'],
    'ewallet'    => ['label' => 'E-wallet',   'icon' => 'device-mobile'],
    'cash'       => ['label' => 'Cash',       'icon' => 'cash'],
    'investment' => ['label' => 'Investment', 'icon' => 'chart-line'],
    'other'      => ['label' => 'Other',      'icon' => 'wallet'],
];

/** Tabler icon names offered for categories. */
const CATEGORY_ICONS = [
    'tools-kitchen-2', 'coffee', 'shopping-cart', 'shopping-bag', 'car', 'bus', 'gas-station',
    'home', 'bolt', 'wifi', 'device-mobile', 'heart-rate-monitor', 'pill', 'school', 'book',
    'movie', 'device-gamepad-2', 'plane', 'gift', 'shirt', 'paw', 'users', 'baby-carriage',
    'receipt', 'receipt-tax', 'building-bank', 'briefcase', 'cash', 'coin', 'trending-up',
    'award', 'heart-handshake', 'tag', 'dots',
];

const GOAL_ICONS = [
    'pig-money', 'shield-check', 'home', 'car', 'plane', 'school', 'device-laptop',
    'device-mobile', 'gift', 'heart', 'diamond', 'beach', 'building-bank', 'target',
];

require FINOTE_ROOT . '/app/finance.php';
require FINOTE_ROOT . '/app/layout.php';
require FINOTE_ROOT . '/app/visuals.php';
