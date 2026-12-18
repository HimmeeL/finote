<?php
/**
 * Google sends the browser back here after "Continue with Google" (app/google.php has the steps).
 * This exact address must be listed in Google Cloud: https://<site>/auth/google.php
 */
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/google.php';

google_finish();
