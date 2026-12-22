<?php
/** Sign out (POST + CSRF only, so a link or image can't log you out). */
require __DIR__ . '/../app/bootstrap.php';

if (!is_post()) {
    redirect('pages/dashboard.php');
}
current_user();   // a remembered device whose session ended gets it back first, and with it its form key
verify_csrf();
logout_user();
session_start();
session_regenerate_id(true);
flash('success', t('You signed out.'));
redirect('auth/login.php');
