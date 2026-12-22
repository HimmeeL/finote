<?php
/**
 * Finote configuration.
 *
 * Every value can come from an environment variable (that is how Render sets them) or,
 * on this laptop, from config/local.php. local.php is private: it is not uploaded to
 * GitHub and the web server never serves it. Anything not set uses the Laragon default.
 *
 *   DB_DRIVER              mysql (Laragon on this laptop) | pgsql (Supabase)
 *   SUPABASE_DB_HOST       Supabase -> Connect -> Session pooler -> host
 *   SUPABASE_DB_USER       ... user (postgres.xxxxxxxx)
 *   SUPABASE_DB_PASSWORD   the database password you chose for the project
 *   APP_URL                the public address, e.g. https://finote.onrender.com
 *   TRUST_PROXY            1 behind Render's proxy (so HTTPS and visitor IPs are seen correctly)
 *   APP_DEBUG              1 shows the technical message on error pages
 */
$local = is_file(__DIR__ . '/local.php') ? (array) require __DIR__ . '/local.php' : [];
$env = static function (string $key, string $default = '') use ($local): string {
    $v = getenv($key);
    if ($v !== false && $v !== '') {
        return $v;
    }
    return isset($local[$key]) && (string) $local[$key] !== '' ? (string) $local[$key] : $default;
};

return [
    'app_name' => 'Finote',
    'timezone' => 'Asia/Jakarta',
    'app_url'  => rtrim($env('APP_URL', $env('RENDER_EXTERNAL_URL', 'http://127.0.0.1:8090')), '/'),

    // Which database Finote uses: 'mysql' (Laragon) or 'pgsql' (Supabase).
    'db_driver' => $env('DB_DRIVER', 'mysql'),

    // Local MySQL (Laragon).
    'db' => [
        'host'    => $env('MYSQL_HOST', '127.0.0.1'),
        'port'    => (int) $env('MYSQL_PORT', '3306'),
        'name'    => $env('MYSQL_DATABASE', 'finote'),
        'user'    => $env('MYSQL_USER', 'root'),
        'pass'    => $env('MYSQL_PASSWORD', ''),
        'charset' => 'utf8mb4',
    ],

    // Supabase (PostgreSQL), "Session pooler" connection.
    'supabase' => [
        'host'    => $env('SUPABASE_DB_HOST'),
        'port'    => (int) $env('SUPABASE_DB_PORT', '5432'),
        'name'    => $env('SUPABASE_DB_NAME', 'postgres'),
        'user'    => $env('SUPABASE_DB_USER'),
        'pass'    => $env('SUPABASE_DB_PASSWORD'),
        // verify-full: the connection is encrypted AND the server must prove it is Supabase, using
        // the certificate authority in config/supabase-ca.crt. Without that check, someone on the
        // same Wi-Fi could pose as the database and catch its password. Emergency switch if Supabase
        // ever changes its certificates: set SUPABASE_SSLMODE=require (Render -> Environment).
        'sslmode' => $env('SUPABASE_SSLMODE', is_file(__DIR__ . '/supabase-ca.crt') ? 'verify-full' : 'require'),
        'sslrootcert' => $env('SUPABASE_SSLROOTCERT', __DIR__ . '/supabase-ca.crt'),
        // 1 = keep the connection open between pages (only for the single local server on this laptop)
        'persistent' => $env('DB_PERSISTENT', '0') === '1',
    ],

    'trust_proxy' => $env('TRUST_PROXY', '0') === '1',
    'debug'       => $env('APP_DEBUG', '0') === '1',

    // Email for "Forgot password" (a 6-digit code). Render's free plan blocks the email (SMTP)
    // ports, so Finote sends over HTTPS through a Google Apps Script web app in a Gmail account
    // (mail/finote-mailer.gs, steps in README). Without these two, the page explains how an admin
    // makes a reset link instead. MAIL_DRIVER=log writes the email to MAIL_LOG_FILE (tests only).
    'mail' => [
        'script_url' => $env('MAIL_SCRIPT_URL'),
        'secret'     => $env('MAIL_SCRIPT_SECRET'),
        'driver'     => $env('MAIL_DRIVER'),
        'log_file'   => $env('MAIL_LOG_FILE'),
    ],

    // "Sign in with Google" (README: Sign in with Google): an OAuth client from Google Cloud.
    // Without these two, no Google button is shown. GOOGLE_TEST_SERVER: Finote's test suite only.
    'google' => [
        'client_id'     => $env('GOOGLE_CLIENT_ID'),
        'client_secret' => $env('GOOGLE_CLIENT_SECRET'),
        'test_server'   => $env('GOOGLE_TEST_SERVER'),
    ],

    // Exchange rates for accounts in dollars or crypto (app/currency.php) need no key.
    // RATES_TEST_SERVER: Finote's test suite only.
    'rates' => [
        'test_server' => $env('RATES_TEST_SERVER'),
    ],

    // The owner's Hyperliquid balance (app/hyperliquid.php): read-only, and only for the Finote account
    // with this id. 30 is the owner's account in the shared database; in any other database nobody has
    // it. HYPERLIQUID_OWNER_ID=0 switches it off. HYPERLIQUID_TEST_SERVER: Finote's test suite only.
    'hyperliquid' => [
        'owner_id'    => (int) $env('HYPERLIQUID_OWNER_ID', $env('DB_DRIVER', 'mysql') === 'pgsql' ? '30' : '0'),
        'test_server' => $env('HYPERLIQUID_TEST_SERVER'),
    ],

    // Forgot password shows the reset link on screen. Never on a public site.
    'reset_link_on_screen' => false,
];
