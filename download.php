<?php
/**
 * Finote for Windows (desktop/): the front page and Settings -> App download Finote-Setup.exe here.
 * The installed app asks here whether there is a newer one (?news) and then fetches it by itself.
 *
 * Only for people who are signed in, and counted: Render's free plan includes 5 GB of traffic a
 * month and the file is almost 100 MB, so the downloads must leave enough for the pages themselves.
 */
require __DIR__ . '/app/bootstrap.php';

const APP_PER_MONTH = 40;   // everybody together, about 4 of the 5 GB
const APP_PER_DAY = 3;      // each person

$user = current_user();
$app = windows_app();

if (isset($_GET['news'])) {
    header('Content-Type: application/json');
    http_response_code($user && $app ? 200 : 404);
    exit($user && $app ? json_encode($app) : '{}');
}
if (!$user) {
    $_SESSION['after_login'] = ['path' => 'pages/profile.php?tab=app', 'at' => time()];
    flash('info', t('Sign in first, then download the app.'));
    redirect('auth/login.php');
}
$back = static function (string $why): never {
    flash('error', $why);
    redirect('pages/profile.php', ['tab' => 'app']);
};
if (!$app) {
    $back(t('The app is not here right now.'));
}

// Counted like the sign-in attempts, under a name nobody can type there (auth/login.php removes old ones).
// This one is written down first and then counted with the others: many at the same moment can't slip through.
$me = '#app ' . $user['id'];
$this_one = insert_id("INSERT INTO login_attempts (email, ip, attempted_at) VALUES (?, '', ?)", [$me, now_dt()]);
$refuse = static function (string $why) use ($back, $this_one): never {
    q('DELETE FROM login_attempts WHERE id = ?', [$this_one]);
    $back($why);
};
if ((int) scalar('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND attempted_at > ?', [$me, date('Y-m-d H:i:s', time() - 86400)]) > APP_PER_DAY) {
    $refuse(t('You downloaded the app {n} times today. Look among your downloads, or try again tomorrow.', ['n' => APP_PER_DAY]));
}
if ((int) scalar("SELECT COUNT(*) FROM login_attempts WHERE email LIKE '#app %' AND attempted_at >= ?", [date('Y-m-01 00:00:00')]) > APP_PER_MONTH) {
    $refuse(t('This month\'s downloads are used up. The app is back on the 1st; until then Finote works the same in your browser.'));
}

session_write_close();   // other pages must not wait for the end of the download
set_time_limit(0);
while (ob_get_level()) {
    ob_end_clean();
}
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="Finote-Setup.exe"');
header('Content-Length: ' . filesize(WINDOWS_SETUP));
readfile(WINDOWS_SETUP);
