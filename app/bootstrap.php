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

// Finote's version, shown at the bottom of Settings. Raise both with every release: README -> Versions.
const FINOTE_VERSION = '1.10.0';
const FINOTE_RELEASED = '2026-12-24';
// The short address people type on their phone (firebase-link/: it only sends them on to the website).
const FINOTE_LINK = 'finote-web.web.app';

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
    if (function_exists('form_request') && form_request() && !headers_sent()) {
        form_json($dbDown ? 503 : 500, ['down' => t($dbDown ? 'Finote can\'t reach the database' : 'Something went wrong')]);
    }
    if (!headers_sent()) {
        http_response_code($dbDown ? 503 : 500);
        header('Content-Type: text/html; charset=utf-8');
    }
    $tr = static fn (string $s): string => htmlspecialchars(function_exists('t') ? t($s) : $s, ENT_QUOTES, 'UTF-8');
    $title = $tr($dbDown ? 'Finote can\'t reach the database' : 'Something went wrong');
    $text = $tr($dbDown ? 'Check your internet connection, then try again. If you use Supabase, open your project once to wake it up.'
                        : 'Nothing was saved. Go back and try again.');
    $detail = config('debug') ? '<pre style="white-space:pre-wrap;font-size:.75rem;color:#667">' . htmlspecialchars($e->getMessage()) . '</pre>' : '';
    echo '<!doctype html><html lang="' . (function_exists('lang') ? lang() : 'en') . '"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Finote</title>'
        . '<style>html{overscroll-behavior:none;font-size:100%;font-size:max(100%,min(40% + .5vw,1.6vh))}</style>'   // the same scale as assets/css/app.css
        . '<body style="margin:0;min-height:100vh;display:grid;place-items:center;font-family:system-ui,sans-serif;background:#F6F8F5;color:#17211C">'
        . '<div style="box-sizing:border-box;max-width:27.5rem;margin:1rem;padding:2rem;background:#fff;border-radius:1.5rem;box-shadow:0 1.25rem 3.125rem -1.875rem #0f462f80;text-align:center">'
        . '<h1 style="font-size:1.375rem;margin:0 0 .5rem">' . $title . '</h1><p style="color:#546159;margin:0 0 1.25rem">' . $text . '</p>' . $detail
        . '<a href="' . htmlspecialchars(function_exists('url') ? url('pages/dashboard.php') : '/', ENT_QUOTES) . '" style="display:inline-block;padding:.75rem 1.375rem;border-radius:99rem;background:#1E7F5C;color:#fff;text-decoration:none;font-weight:700">' . $tr('Back to Finote') . '</a></div></body>';
    exit;
}

/** The database could not be reached (offline, wrong settings, Supabase project paused). */
class FinoteDbUnavailable extends RuntimeException
{
}

require FINOTE_ROOT . '/app/i18n.php';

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
// The "Continue with Google" button's font (Google's guidelines), only the letters it uses.
const CDN_FONT_GOOGLE_BUTTON = 'https://fonts.googleapis.com/css2?family=Roboto:wght@500&text=ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz%20&display=swap';

/** Finote's own test suite only: a fake Google on this computer. Ignored unless it is http://127.0.0.1:port. */
function google_test_server(): string
{
    $t = (string) (((array) config('google', []))['test_server'] ?? '');
    return preg_match('#^http://127\.0\.0\.1:\d{2,5}$#', $t) ? $t : '';
}

/** A fresh random value for this response; only <script> tags that carry it may run (CSP). */
function csp_nonce(): string
{
    static $nonce = null;
    return $nonce ??= base64_encode(random_bytes(18));
}

/**
 * The Content-Security-Policy header. Scripts: only Finote's own files, Chart.js, and inline blocks
 * carrying this response's nonce, so injected markup could never run JavaScript.
 * $formTargets: more sites a form on this page may send the browser to (the "Allow access" page
 * of an AI app sends it back to that app). Calling it again replaces the header.
 */
function send_csp(array $formTargets = []): void
{
    // form-action: Finote's own forms, plus the redirect of "Continue with Google" to Google's sign-in page
    $form = array_merge(["'self'", 'https://accounts.google.com'], google_test_server() !== '' ? [google_test_server()] : [], $formTargets);
    header("Content-Security-Policy: default-src 'self'; "
        . "script-src 'self' 'nonce-" . csp_nonce() . "' " . CDN_CHARTS . '; '
        . "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com " . CDN_ICONS_DIR . '; '
        . "font-src 'self' data: https://fonts.gstatic.com " . CDN_ICONS_DIR . '; '
        . "img-src 'self' data:; connect-src 'self'; manifest-src 'self'; "
        . "frame-ancestors 'none'; base-uri 'self'; form-action " . implode(' ', $form) . "; object-src 'none'");
}

// Security headers for every page.
if (PHP_SAPI !== 'cli' && !headers_sent()) {
    if (is_https()) {
        header('Strict-Transport-Security: max-age=15552000');
    }
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    send_csp();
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
if (PHP_SAPI !== 'cli' && !defined('FINOTE_NO_SESSION')) {
    lang_switch_request();   // ?lang=en|id: remember the language, then reload without it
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

/**
 * The commit this copy runs, 7 characters ('' when unknown): Render's deploy (RENDER_GIT_COMMIT),
 * or the Git checkout of this folder.
 */
function finote_build(): string
{
    $sha = (string) getenv('RENDER_GIT_COMMIT');
    $git = FINOTE_ROOT . '/.git';
    if ($sha === '' && is_file($git . '/HEAD')) {
        $sha = trim((string) file_get_contents($git . '/HEAD'));
        if (preg_match('#^ref: (refs/[A-Za-z0-9._/-]+)$#', $sha, $m) && !str_contains($m[1], '..')) {
            $sha = is_file($git . '/' . $m[1]) ? trim((string) file_get_contents($git . '/' . $m[1])) : '';
            if ($sha === '' && is_file($git . '/packed-refs')) {
                foreach (file($git . '/packed-refs', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                    if (str_ends_with($line, ' ' . $m[1])) {
                        $sha = explode(' ', $line)[0];
                        break;
                    }
                }
            }
        }
    }
    return preg_match('/^[0-9a-f]{7,40}$/', $sha) ? substr($sha, 0, 7) : '';
}

/** True for a copy on this computer (php -S 127.0.0.1:8090 router.php); false on the website. */
function finote_on_this_computer(): bool
{
    $host = strtolower((string) parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
    return in_array($host, ['127.0.0.1', 'localhost'], true);
}

function redirect(string $path, array $query = []): never
{
    $target = preg_match('#^https?://#', $path) ? $path : url($path, $query);
    if (is_post()) {
        form_saved();   // app/forms.php
    }
    if (form_request()) {
        form_answer($target);
    }
    header('Location: ' . $target);
    exit;
}

/** Redirect back to the page the form came from (same-origin only). */
function redirect_back(string $fallback = 'pages/dashboard.php'): never
{
    $ref = $_SERVER['HTTP_REFERER'] ?? '';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    redirect($ref !== '' && parse_url($ref, PHP_URL_HOST) === parse_url('http://' . $host, PHP_URL_HOST) ? $ref : $fallback);
}

// ---------------------------------------------------------------------------
// Output helpers
// ---------------------------------------------------------------------------
/** Base64url without padding (tokens, PKCE, JSON Web Tokens). */
function b64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/** The bytes of a base64url text, or '' when it isn't one. */
function b64url_decode(string $s): string
{
    $s = strtr($s, '-_', '+/');
    return (string) base64_decode($s . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
}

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

const NBSP = "\u{A0}";   // a space that never breaks: "Rp" stays with its number at the end of a line

/** "Rp 1.234.567"  /  money(-5000) => "-Rp 5.000"  /  money(5000, true) => "+Rp 5.000" */
function money($amount, bool $withSign = false): string
{
    $n = (float) $amount;
    $n = round($n);
    $abs = number_format(abs($n), 0, ',', '.');
    if ($n < 0) {
        return '-Rp' . NBSP . $abs;
    }
    return ($withSign && $n > 0 ? '+' : '') . 'Rp' . NBSP . $abs;
}

/** Compact form for charts and small tiles: Rp 1,5 jt / Rp 250 rb / Rp 2,1 M */
function money_short($amount): string
{
    $n = (float) $amount;
    $sign = $n < 0 ? '-' : '';
    $a = abs($n);
    if ($a >= 1_000_000_000_000) {
        $s = rtrim(rtrim(number_format($a / 1_000_000_000_000, 1, ',', '.'), '0'), ',') . NBSP . 'T';
    } elseif ($a >= 1_000_000_000) {
        $s = rtrim(rtrim(number_format($a / 1_000_000_000, 1, ',', '.'), '0'), ',') . NBSP . 'M';
    } elseif ($a >= 1_000_000) {
        $s = rtrim(rtrim(number_format($a / 1_000_000, 1, ',', '.'), '0'), ',') . NBSP . 'jt';
    } elseif ($a >= 1_000) {
        $s = rtrim(rtrim(number_format($a / 1_000, 1, ',', '.'), '0'), ',') . NBSP . 'rb';
    } else {
        $s = number_format($a, 0, ',', '.');
    }
    return $sign . 'Rp' . NBSP . $s;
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

/** Message for an amount field that failed parse_money() (or parse_amount() in another currency). */
function money_error($input, string $what = 'an amount', string $cur = 'IDR'): string
{
    $typed = (string) (is_array($input) ? '' : $input);
    if ((CURRENCIES[$cur]['input'] ?? 0) > 0) {   // with decimals: more ways to write it than whole rupiah or yen
        return preg_match('/\d/', $typed) && parse_amount($typed, $cur) === null
            ? t('Finote can\'t read that amount. Write it like {example}.', ['example' => cur_money(1234.5, $cur)])
            : t('Enter ' . $what . ' greater than zero.');
    }
    return preg_replace('/\D+/', '', $typed) !== '' && parse_money($input) === null
        ? t('That number is too large. The most Finote can store is {max}.', ['max' => money(MONEY_MAX)])
        : t('Enter ' . $what . ' greater than zero.');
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

// fmt_date(), fmt_day(), month_name() and the other date texts: app/i18n.php (in the chosen language)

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
    $sent = $_SERVER['HTTP_X_FINOTE_FORM'] ?? $_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $good = is_string($sent) && hash_equals(csrf_token(), $sent);
    if (form_request()) {
        form_check($good);   // app/forms.php
        return;
    }
    // Signing in (or up) on a page that was open while the server restarted: the server forgot that
    // page's key. The browser itself says which site a form comes from; no page can fake that header.
    if (!$good && !uid() && ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'same-origin') {
        return;
    }
    if (!$good) {
        http_response_code(419);
        flash('error', t('Your session expired. Try again.'));
        redirect_back();
    }
}

/** type: success | info | warning | error ('error' always means: nothing was saved) */
function flash(string $type, string $message): void
{
    if ($type === 'error' && form_request()) {
        $GLOBALS['__finote_form_errors'][] = $message;   // the page is still there and shows it in its form
        return;
    }
    $GLOBALS['__finote_form_said'] = true;
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

/** The browser only asks for this page ahead of a click (app.js, "The next page ahead of time"); maybe nobody will see it. */
function only_ahead(): bool
{
    return str_contains((string) ($_SERVER['HTTP_SEC_PURPOSE'] ?? ''), 'prefetch');
}

function take_flashes(): array
{
    if (only_ahead()) {
        return [];   // they wait for a page that is really opened
    }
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
const SESSION_IDLE = 7200;   // a session ends after 2 hours without activity
const SESSION_MAX  = 43200;  // and 12 hours after it began, whatever happens
                             // (with "Remember me" a new one then starts by itself, see below)
const REMEMBER_DAYS = 400;   // "Remember me" lasts until Sign out: use moves its end 400 days ahead again
                             // (the longest a browser keeps a cookie)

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

/** False for an account made with Google that has no password yet (a marker starting with "!" is stored). */
function has_password(string $hash): bool
{
    return $hash !== '' && $hash[0] !== '!';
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
            remember_in_use($now);
        }
    }
    if (!$user) {
        unset($_SESSION['user_id'], $_SESSION['auth_fp'], $_SESSION['login_at'], $_SESSION['seen_at'], $_SESSION['remember']);
        $user = remember_try('remember_resume');   // the server restarted, or "Remember me": sign this browser in again
    }
    return $user;
}

/** After a password change: keep this session signed in (every other one is signed out). */
function refresh_session_auth(int $userId): void
{
    $remembered = !empty($_SESSION['remember']);
    session_regenerate_id(true);
    $_SESSION['auth_fp'] = session_fingerprint($userId, (string) scalar('SELECT password FROM users WHERE id = ?', [$userId]));
    $_SESSION['seen_at'] = time();
    // "Remember me" tokens made with the old password stop working everywhere; this device gets a new one.
    remember_try(fn () => remember_forget_all($userId));
    remember_try(fn () => ai_forget_all($userId));   // AI apps connect again too
    remember_try(fn () => remember_issue($userId, $remembered));
}

function uid(): int
{
    return (int) (current_user()['id'] ?? 0);
}

function require_login(): array
{
    $u = current_user();
    if (!$u) {
        if (form_request()) {
            form_json(401, ['login' => url('auth/login.php')]);
        }
        if (!empty($_SERVER['HTTP_REFERER'])) {   // (the app opened while signed out: the sign-in page says it by itself)
            flash('info', t('Sign in to continue.'));
        }
        redirect('auth/login.php');
    }
    if (!is_post()) {
        $GLOBALS['__finote_seen'] = seen_now((int) $u['id']);   // before the page reads anything (app/forms.php)
    }
    return $u;
}

function guest_only(): void
{
    if (current_user()) {
        redirect_after_login();
    }
}

/**
 * Where a sign-in goes: the Dashboard, or back to the page that sent the visitor to sign in first
 * (for 30 minutes): an AI app's "Allow access" (oauth/authorize.php), or the Windows app (download.php).
 */
function redirect_after_login(): never
{
    $next = $_SESSION['after_login'] ?? null;
    unset($_SESSION['after_login']);
    if (is_array($next) && time() - (int) ($next['at'] ?? 0) < 1800
        && is_string($next['path'] ?? null) && preg_match('#^(oauth/authorize\.php\?|pages/profile\.php\?tab=app$)#D', $next['path'])) {
        redirect($next['path']);
    }
    redirect('pages/dashboard.php');
}

// Usernames: a short name to sign in with instead of a long email address. They have a table of
// their own, so an account made before 1.6.0 simply has none until its owner picks one in Settings.
// Kept in small letters; never an "@", so a username can't be mistaken for someone's email address.
const USERNAME_RULE = '/^(?=.*[a-z0-9])[a-z0-9._]{3,20}$/D';

/** What was typed as a username, ready to keep or look up. */
function username_clean($typed): string
{
    return is_string($typed) ? strtolower(trim($typed)) : '';
}

/** Why this username can't be used, or null when it can. $uid: the account it is for (0: a new one). */
function username_error(string $name, int $uid = 0): ?string
{
    if (!preg_match(USERNAME_RULE, $name)) {
        return t('Use 3 to 20 letters, numbers, dots, or underscores.');
    }
    $owner = (int) auto_q('usernames', 'SELECT user_id FROM usernames WHERE username = ?', [$name])->fetchColumn();
    return $owner && $owner !== $uid ? t('That username is taken. Try another one.') : null;
}

/** The username of an account, '' when it has none. */
function username_of(int $uid): string
{
    return (string) auto_q('usernames', 'SELECT username FROM usernames WHERE user_id = ?', [$uid])->fetchColumn();
}

/** Set or change it, or remove it with ''. Call username_error() first (it also makes the table). */
function username_save(int $uid, string $name): void
{
    q('DELETE FROM usernames WHERE user_id = ?', [$uid]);
    if ($name !== '') {
        q('INSERT INTO usernames (user_id, username, created_at) VALUES (?, ?, ?)', [$uid, $name, now_dt()]);
    }
}

/** Could this be an email address or a username at all? (Both in small letters.) */
function login_looks_right(string $login): bool
{
    return str_contains($login, '@')
        ? filter_var($login, FILTER_VALIDATE_EMAIL) !== false && strlen($login) <= 150
        : preg_match(USERNAME_RULE, $login) === 1;
}

/** The account behind what was typed at sign-in, an email address or a username; null when there is none. */
function user_by_login(string $login): ?array
{
    if (str_contains($login, '@')) {
        return row('SELECT * FROM users WHERE email = ?', [$login]);
    }
    return auto_q('usernames', 'SELECT u.* FROM usernames n JOIN users u ON u.id = n.user_id WHERE n.username = ?', [$login])->fetch() ?: null;
}

function login_user(array $user, bool $remember = false): void
{
    remember_try('remember_forget');   // a token this browser kept from an earlier sign-in stops working
    session_regenerate_id(true);
    $id = (int) $user['id'];
    unset($_SESSION['csrf']); // a new CSRF token for the signed-in session
    $_SESSION['user_id'] = $id;
    $_SESSION['auth_fp'] = session_fingerprint($id, (string) scalar('SELECT password FROM users WHERE id = ?', [$id]));
    $_SESSION['login_at'] = $_SESSION['seen_at'] = time();
    q('UPDATE users SET last_login_at = ? WHERE id = ?', [now_dt(), $id]);
    remember_try(fn () => remember_issue($id, $remember));
}

function logout_user(): void
{
    remember_try('remember_forget');   // Sign out also ends "Remember me" on this device
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'] ?? '', $p['secure'], $p['httponly']);
    }
    session_destroy();
}

// ---------------------------------------------------------------------------
// "Remember me": stay signed in on this device until Sign out
// ---------------------------------------------------------------------------
// The browser keeps a random "selector.validator" in an HttpOnly cookie. The database keeps the
// selector and only the SHA-256 hash of the validator, so a copy of the table cannot sign anyone
// in. A token stops working on Sign out and when the password is changed or reset (it is tied to
// the password like a session). Finote is now used by its owner on their own devices, so (their
// choice, 2026-12-21) a token has no fixed end: using it, at most once a day, moves its end
// REMEMBER_DAYS days ahead again. Only a device left unused for that long has to sign in again.
//
// Without "Remember me" the browser gets a token too, a short one: the website's server restarts
// after every quiet and forgets who was signed in, and nobody should have to sign in again (with a
// form half filled in) because of that. It ends exactly like the sign-in it belongs to: when the
// browser is closed, SESSION_IDLE after the last use, and SESSION_MAX after the start.

/**
 * Remember me is a convenience: if its database work fails, signing in and out still work (the
 * error is logged). Failing is safe: a token that can't be checked signs nobody in, and tokens
 * of an old password never pass the password check even if they couldn't be deleted.
 */
function remember_try(callable $fn)
{
    try {
        return $fn();
    } catch (Throwable $e) {
        error_log('Finote remember-me: ' . $e->getMessage());
        return null;
    }
}

function remember_cookie_name(): string
{
    // __Host-: over HTTPS the browser accepts this cookie only from this exact site, for path /
    return is_https() ? '__Host-finote_remember' : 'finote_remember';
}

/** [selector, validator] from this browser's cookie, or null. */
function remember_cookie(): ?array
{
    $v = $_COOKIE[remember_cookie_name()] ?? '';
    return is_string($v) && preg_match('/^([a-f0-9]{24})\.([a-f0-9]{64})$/', $v, $m) ? [$m[1], $m[2]] : null;
}

function remember_set_cookie(string $value, int $expires): void
{
    if (!headers_sent()) {
        setcookie(remember_cookie_name(), $value, ['expires' => $expires, 'path' => '/', 'secure' => is_https(),
            'httponly' => true, 'samesite' => 'Lax']);
    }
    $_COOKIE[remember_cookie_name()] = $value;
}

function remember_drop_cookie(): void
{
    if (isset($_COOKIE[remember_cookie_name()]) && !headers_sent()) {
        setcookie(remember_cookie_name(), '', ['expires' => 1, 'path' => '/', 'secure' => is_https(),
            'httponly' => true, 'samesite' => 'Lax']);
    }
    unset($_COOKIE[remember_cookie_name()]);
}

/** True when the error only says a table isn't there yet. */
function missing_table(PDOException $e): bool
{
    return in_array((string) $e->getCode(), ['42P01', '42S02'], true); // PostgreSQL, MySQL
}

/** True when a value that must be unique is there already (someone else was a moment earlier). */
function already_there(PDOException $e): bool
{
    return (string) $e->getCode() === '23505' || (int) ($e->errorInfo[1] ?? 0) === 1062;   // PostgreSQL, MySQL
}

/**
 * Tables added after the first release (remember_tokens, reset_codes, google_accounts, ai_grants, usernames,
 * those for other currencies, form_keys and hyperliquid_links) make themselves the first time they are needed,
 * so an existing database needs no manual step. q() on such a table: if it isn't there yet, it is
 * made and the query runs again.
 */
function auto_q(string $table, string $sql, array $params = []): PDOStatement
{
    try {
        return q($sql, $params);
    } catch (PDOException $e) {
        if (!missing_table($e) || db()->inTransaction()) {
            throw $e;
        }
    }
    try {
        auto_table_create($table);
    } catch (PDOException $e) {
        error_log("Finote: could not create $table: " . $e->getMessage()); // or another request just did
    }
    return q($sql, $params);
}

/** The same definitions as in database/schema.sql and database/supabase.sql. */
function auto_table_create(string $table): void
{
    $pg = db_driver() === 'pgsql';
    $ddl = [
        'remember_tokens' => $pg ? [<<<'SQL'
            CREATE TABLE IF NOT EXISTS remember_tokens (
                id              INTEGER GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                user_id         INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                selector        CHAR(24) NOT NULL UNIQUE,
                validator_hash  CHAR(64) NOT NULL,
                fp              CHAR(64) NOT NULL,
                expires_at      TIMESTAMP NOT NULL,
                last_used_at    TIMESTAMP NULL,
                created_at      TIMESTAMP NOT NULL DEFAULT now()
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS idx_rt_user ON remember_tokens (user_id)',
            'CREATE INDEX IF NOT EXISTS idx_rt_expires ON remember_tokens (expires_at)',
        ] : [<<<'SQL'
            CREATE TABLE IF NOT EXISTS remember_tokens (
                id              INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
                user_id         INT UNSIGNED NOT NULL,
                selector        CHAR(24) NOT NULL,
                validator_hash  CHAR(64) NOT NULL,
                fp              CHAR(64) NOT NULL,
                expires_at      DATETIME NOT NULL,
                last_used_at    DATETIME NULL,
                created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_rt_selector (selector),
                KEY idx_rt_user (user_id),
                KEY idx_rt_expires (expires_at),
                CONSTRAINT fk_rt_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL],
        'reset_codes' => $pg ? [<<<'SQL'
            CREATE TABLE IF NOT EXISTS reset_codes (
                id          INTEGER GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                user_id     INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                code_hash   VARCHAR(255) NOT NULL,
                attempts    SMALLINT NOT NULL DEFAULT 0,
                expires_at  TIMESTAMP NOT NULL,
                used_at     TIMESTAMP NULL,
                created_at  TIMESTAMP NOT NULL
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS idx_rc_user ON reset_codes (user_id, created_at)',
            'CREATE INDEX IF NOT EXISTS idx_rc_created ON reset_codes (created_at)',
        ] : [<<<'SQL'
            CREATE TABLE IF NOT EXISTS reset_codes (
                id          INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
                user_id     INT UNSIGNED NOT NULL,
                code_hash   VARCHAR(255) NOT NULL,
                attempts    TINYINT UNSIGNED NOT NULL DEFAULT 0,
                expires_at  DATETIME NOT NULL,
                used_at     DATETIME NULL,
                created_at  DATETIME NOT NULL,
                KEY idx_rc_user (user_id, created_at),
                KEY idx_rc_created (created_at),
                CONSTRAINT fk_rc_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL],
        'google_accounts' => $pg ? [<<<'SQL'
            CREATE TABLE IF NOT EXISTS google_accounts (
                id             INTEGER GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                user_id        INTEGER NOT NULL UNIQUE REFERENCES users(id) ON DELETE CASCADE,
                google_sub     VARCHAR(255) NOT NULL UNIQUE,
                email          VARCHAR(150) NOT NULL,
                created_at     TIMESTAMP NOT NULL,
                last_login_at  TIMESTAMP NULL
            )
            SQL,
        ] : [<<<'SQL'
            CREATE TABLE IF NOT EXISTS google_accounts (
                id             INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
                user_id        INT UNSIGNED NOT NULL,
                google_sub     VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                email          VARCHAR(150) NOT NULL,
                created_at     DATETIME NOT NULL,
                last_login_at  DATETIME NULL,
                UNIQUE KEY uq_ga_sub (google_sub),
                UNIQUE KEY uq_ga_user (user_id),
                CONSTRAINT fk_ga_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL],
        // A short name to sign in with instead of the email address. Accounts without one have no row.
        'usernames' => $pg ? [<<<'SQL'
            CREATE TABLE IF NOT EXISTS usernames (
                id          INTEGER GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                user_id     INTEGER NOT NULL UNIQUE REFERENCES users(id) ON DELETE CASCADE,
                username    VARCHAR(20) NOT NULL UNIQUE,
                created_at  TIMESTAMP NOT NULL
            )
            SQL,
        ] : [<<<'SQL'
            CREATE TABLE IF NOT EXISTS usernames (
                id          INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
                user_id     INT UNSIGNED NOT NULL,
                username    VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                created_at  DATETIME NOT NULL,
                UNIQUE KEY uq_un_user (user_id),
                UNIQUE KEY uq_un_name (username),
                CONSTRAINT fk_un_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL],
        // AI apps the user allowed in (app/ai.php). Only SHA-256 hashes of codes and tokens are kept.
        'ai_grants' => $pg ? [<<<'SQL'
            CREATE TABLE IF NOT EXISTS ai_grants (
                id                 INTEGER GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                user_id            INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                client_key         CHAR(64) NOT NULL,
                client_name        VARCHAR(100) NOT NULL,
                redirect_uri       VARCHAR(255) NOT NULL,
                resource           VARCHAR(255) NOT NULL,
                code_hash          CHAR(64) NULL UNIQUE,
                code_challenge     VARCHAR(128) NULL,
                code_expires_at    TIMESTAMP NULL,
                access_hash        CHAR(64) NULL UNIQUE,
                access_expires_at  TIMESTAMP NULL,
                access_used_at     TIMESTAMP NULL,
                refresh_hash       CHAR(64) NULL UNIQUE,
                prev_refresh_hash  CHAR(64) NULL,
                window_at          TIMESTAMP NULL,
                window_calls       INTEGER NOT NULL DEFAULT 0,
                created_at         TIMESTAMP NOT NULL,
                connected_at       TIMESTAMP NULL,
                last_used_at       TIMESTAMP NULL
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS idx_ag_user ON ai_grants (user_id)',
            'CREATE INDEX IF NOT EXISTS idx_ag_prev ON ai_grants (prev_refresh_hash)',
        ] : [<<<'SQL'
            CREATE TABLE IF NOT EXISTS ai_grants (
                id                 INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
                user_id            INT UNSIGNED NOT NULL,
                client_key         CHAR(64) NOT NULL,
                client_name        VARCHAR(100) NOT NULL,
                redirect_uri       VARCHAR(255) NOT NULL,
                resource           VARCHAR(255) NOT NULL,
                code_hash          CHAR(64) NULL,
                code_challenge     VARCHAR(128) NULL,
                code_expires_at    DATETIME NULL,
                access_hash        CHAR(64) NULL,
                access_expires_at  DATETIME NULL,
                access_used_at     DATETIME NULL,
                refresh_hash       CHAR(64) NULL,
                prev_refresh_hash  CHAR(64) NULL,
                window_at          DATETIME NULL,
                window_calls       INT UNSIGNED NOT NULL DEFAULT 0,
                created_at         DATETIME NOT NULL,
                connected_at       DATETIME NULL,
                last_used_at       DATETIME NULL,
                UNIQUE KEY uq_ag_code (code_hash),
                UNIQUE KEY uq_ag_access (access_hash),
                UNIQUE KEY uq_ag_refresh (refresh_hash),
                KEY idx_ag_user (user_id),
                KEY idx_ag_prev (prev_refresh_hash),
                CONSTRAINT fk_ag_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL],
        // Accounts in another currency (app/currency.php). A rupiah account has no row here.
        'account_currency' => $pg ? [<<<'SQL'
            CREATE TABLE IF NOT EXISTS account_currency (
                id          INTEGER GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                account_id  INTEGER NOT NULL UNIQUE REFERENCES accounts(id) ON DELETE CASCADE,
                user_id     INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                currency    VARCHAR(10) NOT NULL,
                opening     NUMERIC(28,8) NOT NULL DEFAULT 0,
                created_at  TIMESTAMP NOT NULL
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS idx_ac_user ON account_currency (user_id)',
        ] : [<<<'SQL'
            CREATE TABLE IF NOT EXISTS account_currency (
                id          INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
                account_id  INT UNSIGNED NOT NULL,
                user_id     INT UNSIGNED NOT NULL,
                currency    VARCHAR(10) NOT NULL,
                opening     DECIMAL(28,8) NOT NULL DEFAULT 0,
                created_at  DATETIME NOT NULL,
                UNIQUE KEY uq_ac_account (account_id),
                KEY idx_ac_user (user_id),
                CONSTRAINT fk_ac_account FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE CASCADE,
                CONSTRAINT fk_ac_user    FOREIGN KEY (user_id)    REFERENCES users(id)    ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL],
        // An entry's amount in such an account's own currency (its rupiah value stays in transactions/transfers).
        'foreign_amounts' => $pg ? [<<<'SQL'
            CREATE TABLE IF NOT EXISTS foreign_amounts (
                id              INTEGER GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                user_id         INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                account_id      INTEGER NOT NULL REFERENCES accounts(id) ON DELETE CASCADE,
                transaction_id  INTEGER NULL UNIQUE REFERENCES transactions(id) ON DELETE CASCADE,
                transfer_id     INTEGER NULL REFERENCES transfers(id) ON DELETE CASCADE,
                amount          NUMERIC(28,8) NOT NULL,
                UNIQUE (transfer_id, account_id)
            )
            SQL,
            'CREATE INDEX IF NOT EXISTS idx_fa_user ON foreign_amounts (user_id)',
            'CREATE INDEX IF NOT EXISTS idx_fa_account ON foreign_amounts (account_id)',
        ] : [<<<'SQL'
            CREATE TABLE IF NOT EXISTS foreign_amounts (
                id              INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
                user_id         INT UNSIGNED NOT NULL,
                account_id      INT UNSIGNED NOT NULL,
                transaction_id  INT UNSIGNED NULL,
                transfer_id     INT UNSIGNED NULL,
                amount          DECIMAL(28,8) NOT NULL,
                UNIQUE KEY uq_fa_transaction (transaction_id),
                UNIQUE KEY uq_fa_transfer (transfer_id, account_id),
                KEY idx_fa_user (user_id),
                KEY idx_fa_account (account_id),
                CONSTRAINT fk_fa_user        FOREIGN KEY (user_id)        REFERENCES users(id)        ON DELETE CASCADE,
                CONSTRAINT fk_fa_account     FOREIGN KEY (account_id)     REFERENCES accounts(id)     ON DELETE CASCADE,
                CONSTRAINT fk_fa_transaction FOREIGN KEY (transaction_id) REFERENCES transactions(id) ON DELETE CASCADE,
                CONSTRAINT fk_fa_transfer    FOREIGN KEY (transfer_id)    REFERENCES transfers(id)    ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL],
        // Rupiah for one unit, one row per currency and day. The row '*' only notes the last try.
        'exchange_rates' => $pg ? [<<<'SQL'
            CREATE TABLE IF NOT EXISTS exchange_rates (
                id          INTEGER GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                currency    VARCHAR(10) NOT NULL,
                day         DATE NOT NULL,
                idr         NUMERIC(24,8) NOT NULL,
                source      VARCHAR(20) NOT NULL,
                fetched_at  TIMESTAMP NOT NULL,
                UNIQUE (currency, day)
            )
            SQL,
        ] : [<<<'SQL'
            CREATE TABLE IF NOT EXISTS exchange_rates (
                id          INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
                currency    VARCHAR(10) NOT NULL,
                day         DATE NOT NULL,
                idr         DECIMAL(24,8) NOT NULL,
                source      VARCHAR(20) NOT NULL,
                fetched_at  DATETIME NOT NULL,
                UNIQUE KEY uq_er_day (currency, day)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL],
        // Forms that were saved already, so that none is saved twice (app/forms.php), and two rows per account:
        // 'notes', the key that locks what is typed but not saved yet on its devices, and 'changed', which is
        // another one after every change (then its open pages show it by themselves).
        'form_keys' => $pg ? [<<<'SQL'
            CREATE TABLE IF NOT EXISTS form_keys (
                id          INTEGER GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                user_id     INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                form_key    VARCHAR(32) NOT NULL,
                detail      VARCHAR(64) NULL,
                created_at  TIMESTAMP NOT NULL,
                UNIQUE (user_id, form_key)
            )
            SQL,
        ] : [<<<'SQL'
            CREATE TABLE IF NOT EXISTS form_keys (
                id          INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
                user_id     INT UNSIGNED NOT NULL,
                form_key    VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                detail      VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
                created_at  DATETIME NOT NULL,
                UNIQUE KEY uq_fk_form (user_id, form_key),
                CONSTRAINT fk_fk_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL],
        // The owner's Hyperliquid wallet (app/hyperliquid.php): its public address and the last balance read.
        'hyperliquid_links' => $pg ? [<<<'SQL'
            CREATE TABLE IF NOT EXISTS hyperliquid_links (
                id          INTEGER GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                user_id     INTEGER NOT NULL UNIQUE REFERENCES users(id) ON DELETE CASCADE,
                address     CHAR(42) NOT NULL,
                snapshot    TEXT NOT NULL,
                fetched_at  TIMESTAMP NOT NULL,
                checked_at  TIMESTAMP NOT NULL,
                created_at  TIMESTAMP NOT NULL
            )
            SQL,
        ] : [<<<'SQL'
            CREATE TABLE IF NOT EXISTS hyperliquid_links (
                id          INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
                user_id     INT UNSIGNED NOT NULL,
                address     CHAR(42) NOT NULL,
                snapshot    TEXT NOT NULL,
                fetched_at  DATETIME NOT NULL,
                checked_at  DATETIME NOT NULL,
                created_at  DATETIME NOT NULL,
                UNIQUE KEY uq_hl_user (user_id),
                CONSTRAINT fk_hl_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL],
    ][$table] ?? null;
    if ($ddl === null) {
        throw new InvalidArgumentException("No definition for table $table");
    }
    if (!$pg) {
        foreach ($ddl as $sql) {
            db()->exec($sql);
        }
        return;
    }
    // Supabase: closed to the public REST API (anon keys), like every other Finote table.
    $ddl[] = "ALTER TABLE $table ENABLE ROW LEVEL SECURITY";
    $ddl[] = "DO \$\$ BEGIN
        IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'anon') AND EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'authenticated') THEN
            REVOKE ALL ON TABLE $table FROM anon, authenticated;
            REVOKE ALL ON SEQUENCE {$table}_id_seq FROM anon, authenticated;
        END IF;
    END \$\$";
    db_transaction(function (PDO $pdo) use ($ddl): void {
        foreach ($ddl as $sql) {
            $pdo->exec($sql);
        }
    });
}

/**
 * The form key (CSRF token) of a signed-in browser. It is made from the secret half of its cookie,
 * so it is the same again after the server restarted and forgot the session: what was being typed
 * meanwhile can still be saved. Pages show only this hash; the secret can't be worked
 * out from it, and nobody without the secret can make it.
 */
function remember_form_key(string $validator): string
{
    return hash_hmac('sha256', 'finote form key', $validator);
}

/** Give this browser a token for the signed-in user. $long: "Remember me", until Sign out; otherwise see above. */
function remember_issue(int $userId, bool $long): void
{
    $selector = bin2hex(random_bytes(12));
    $validator = bin2hex(random_bytes(32));
    $expires = time() + ($long ? REMEMBER_DAYS * 86400 : SESSION_MAX);
    $fp = session_fingerprint($userId, (string) scalar('SELECT password FROM users WHERE id = ?', [$userId]));
    auto_q('remember_tokens', 'INSERT INTO remember_tokens (user_id, selector, validator_hash, fp, expires_at, last_used_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$userId, $selector, hash('sha256', $validator), $fp, date('Y-m-d H:i:s', $expires), now_dt(), now_dt()]);
    remember_set_cookie($selector . '.' . $validator, $long ? $expires : 0);
    $_SESSION['remember'] = $long ? 1 : 0;
    $_SESSION['token_at'] = time();
    $_SESSION['csrf'] = remember_form_key($validator);
    // Tidy up: tokens past their date, and any beyond the 10 newest of this account (of each kind,
    // so that signing in on other computers never signs out a phone that is remembered).
    q('DELETE FROM remember_tokens WHERE expires_at < ?', [now_dt()]);
    $kind = 'user_id = ? AND expires_at ' . ($long ? '>' : '<=') . ' ?';
    $day = date('Y-m-d H:i:s', time() + 86400);
    $cut = scalar("SELECT id FROM remember_tokens WHERE $kind ORDER BY id DESC LIMIT 1 OFFSET 9", [$userId, $day]);
    if ($cut) {
        q("DELETE FROM remember_tokens WHERE $kind AND id < ?", [$userId, $day, $cut]);
    }
}

/** A short token is as old as the last use of its sign-in; that is written down every 10 minutes. */
function remember_in_use(int $now): void
{
    $tok = remember_cookie();
    if ($tok && ($_SESSION['remember'] ?? 1) === 0 && $now - (int) ($_SESSION['token_at'] ?? 0) >= 600) {
        $_SESSION['token_at'] = $now;
        remember_try(fn () => q('UPDATE remember_tokens SET last_used_at = ? WHERE selector = ?', [now_dt(), $tok[0]]));
    }
}

/**
 * No signed-in session, but maybe a token (the cookie): when it is good, this browser is signed in
 * again with a new session. Returns the user, or null.
 */
function remember_resume(): ?array
{
    $tok = remember_cookie();
    if (!$tok) {
        remember_drop_cookie();   // a cookie that isn't a token at all
        return null;
    }
    if (session_status() !== PHP_SESSION_ACTIVE || headers_sent()) {
        return null;
    }
    [$selector, $validator] = $tok;
    $t = auto_q('remember_tokens', 'SELECT t.id AS token_id, t.user_id, t.validator_hash, t.fp, t.expires_at, t.last_used_at, t.created_at AS issued_at, u.password,
                            u.id, u.fullname, u.email, u.theme, u.created_at, u.last_login_at
                     FROM remember_tokens t JOIN users u ON u.id = t.user_id WHERE t.selector = ?', [$selector])->fetch();
    $now = time();
    $short = $t && strtotime((string) $t['expires_at']) - strtotime((string) $t['issued_at']) <= SESSION_MAX;
    $good = $t
        && hash_equals((string) $t['validator_hash'], hash('sha256', $validator))
        && strtotime((string) $t['expires_at']) > $now
        // never further away than a renewal can put it
        && strtotime((string) $t['expires_at']) <= $now + REMEMBER_DAYS * 86400 + 3600
        && (!$short || strtotime((string) $t['last_used_at']) >= $now - SESSION_IDLE - 600)
        && hash_equals((string) $t['fp'], session_fingerprint((int) $t['user_id'], (string) $t['password']));
    if (!$good) {
        remember_drop_cookie();
        if ($t) {
            q('DELETE FROM remember_tokens WHERE id = ?', [$t['token_id']]);   // wrong, too old, or an old password
        }
        return null;
    }
    if ($short) {
        q('UPDATE remember_tokens SET last_used_at = ? WHERE id = ?', [now_dt(), $t['token_id']]);
    } elseif (strtotime((string) ($t['last_used_at'] ?? '')) < $now - 86400) {
        // In use: once a day the end moves REMEMBER_DAYS days ahead again, in the database and the cookie.
        $expires = $now + REMEMBER_DAYS * 86400;
        q('UPDATE remember_tokens SET last_used_at = ?, expires_at = ? WHERE id = ?', [now_dt(), date('Y-m-d H:i:s', $expires), $t['token_id']]);
        remember_set_cookie($selector . '.' . $validator, $expires);
    }
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $t['user_id'];
    $_SESSION['auth_fp'] = (string) $t['fp'];
    $_SESSION['login_at'] = $short ? strtotime((string) $t['issued_at']) : $now;
    $_SESSION['seen_at'] = $_SESSION['token_at'] = $now;
    $_SESSION['remember'] = $short ? 0 : 1;
    $_SESSION['csrf'] = remember_form_key($validator);
    return array_intersect_key($t, array_flip(['id', 'fullname', 'email', 'theme', 'created_at', 'last_login_at']));
}

/** This browser's token stops working and its cookie goes (Sign out, a new sign-in). */
function remember_forget(): void
{
    $tok = remember_cookie();
    remember_drop_cookie();   // first, so the cookie goes even if the database can't be reached
    unset($_SESSION['remember']);
    if ($tok) {
        try {
            q('DELETE FROM remember_tokens WHERE selector = ? AND validator_hash = ?', [$tok[0], hash('sha256', $tok[1])]);
        } catch (PDOException $e) {
            if (!missing_table($e)) {
                throw $e;
            }
        }
    }
}

/** Every token of this account stops working (password changed or reset). */
function remember_forget_all(int $userId): void
{
    try {
        q('DELETE FROM remember_tokens WHERE user_id = ?', [$userId]);
    } catch (PDOException $e) {
        if (!missing_table($e)) {
            throw $e;
        }
    }
}

/** Every AI app connected to this account is disconnected (password changed or reset; see app/ai.php). */
function ai_forget_all(int $userId): void
{
    try {
        q('DELETE FROM ai_grants WHERE user_id = ?', [$userId]);
    } catch (PDOException $e) {
        if (!missing_table($e)) {
            throw $e;
        }
    }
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
    if (lang() === 'en') {   // English has no greeting for the night: "good night" says goodbye
        return $h < 12 ? 'Good morning' : ($h < 18 ? 'Good afternoon' : 'Good evening');
    }
    return t($h < 11 ? 'Good morning' : ($h < 15 ? 'Good afternoon' : ($h < 19 ? 'Good evening' : 'Good night')));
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
    'blue'   => 'Blue',
    'rose'   => 'Rose',
    'pink'   => 'Pink',
    'violet' => 'Grape',
    'brown'  => 'Mauve',
    'slate'  => 'Stone',
];

/** Old colour keys from earlier versions. */
const PALETTE_LEGACY = ['sky' => 'blue'];

/** Hex for each palette key - used ONLY where CSS can't reach (Chart.js canvases). */
const PALETTE_HEX = [
    'orange' => '#9C4A7F',
    'amber'  => '#DDB521',
    'lime'   => '#84B814',
    'green'  => '#2FA35A',
    'teal'   => '#16A08A',
    'blue'   => '#2590E0',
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
    'bank'       => ['label' => 'Bank',       'icon' => 'building-bank', 'color' => 'blue'],
    'ewallet'    => ['label' => 'E-wallet',   'icon' => 'device-mobile', 'color' => 'violet'],
    'cash'       => ['label' => 'Cash',       'icon' => 'cash',          'color' => 'lime'],
    'investment' => ['label' => 'Investment', 'icon' => 'chart-line',    'color' => 'pink'],
    'other'      => ['label' => 'Other',      'icon' => 'wallet',        'color' => 'amber'],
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

require FINOTE_ROOT . '/app/forms.php';
require_once FINOTE_ROOT . '/app/http.php';
require FINOTE_ROOT . '/app/currency.php';
require FINOTE_ROOT . '/app/hyperliquid.php';
require FINOTE_ROOT . '/app/finance.php';
require FINOTE_ROOT . '/app/layout.php';
require FINOTE_ROOT . '/app/visuals.php';
