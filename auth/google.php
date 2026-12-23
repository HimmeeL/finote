<?php
/**
 * Google sends the browser back here after "Continue with Google" (app/google.php has the steps).
 * This exact address must be listed in Google Cloud: https://<site>/auth/google.php
 *
 * The Windows app (desktop/main.js) asks Google in the normal browser and puts ".app.<port>" behind
 * the state. This browser then hands the answer to the app on the same computer, and the app opens it
 * here again: only its window has the session that knows the state, so nobody else can use the answer.
 */
if (is_string($_GET['state'] ?? null) && preg_match('/^([0-9a-f]{32})\.app\.(\d{4,5})$/D', $_GET['state'], $m) && $m[2] >= 1024 && $m[2] <= 65535) {
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('Location: http://127.0.0.1:' . $m[2] . '/google?' . http_build_query(['state' => $m[1]] + $_GET));
    exit;
}
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/google.php';

google_finish();
