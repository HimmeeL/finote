<?php
/**
 * Copy this file to config/local.php and fill it in (local.php stays on this laptop only).
 *
 * Supabase: open your project -> Connect -> "Session pooler" and copy host and user from there.
 * The password is the database password you chose when you created the project.
 */
return [
    'DB_DRIVER'            => 'pgsql',          // 'mysql' = Laragon on this laptop, 'pgsql' = Supabase
    'SUPABASE_DB_HOST'     => '',               // e.g. aws-0-ap-southeast-1.pooler.supabase.com
    'SUPABASE_DB_USER'     => '',               // e.g. postgres.abcdefghijklmnop
    'SUPABASE_DB_PASSWORD' => '',
    'DB_PERSISTENT'        => '1',              // keep the Supabase connection open between pages (faster here)
    'APP_URL'              => '',               // after Render: https://your-app.onrender.com
    // Forgot-password email through Gmail (README: Password reset email)
    'MAIL_SCRIPT_URL'      => '',               // the Apps Script web app URL (ends in /exec)
    'MAIL_SCRIPT_SECRET'   => '',               // same long random text as SECRET in the script
    // Sign in with Google (README: Sign in with Google): the OAuth client from Google Cloud
    'GOOGLE_CLIENT_ID'     => '',               // ends in .apps.googleusercontent.com
    'GOOGLE_CLIENT_SECRET' => '',
];
