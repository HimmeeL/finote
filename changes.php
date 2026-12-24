<?php
/**
 * Has anything changed since this page was sent? Asked every few seconds by the pages somebody is looking at
 * (assets/js/live.js); after a "yes" a page fetches itself again and shows what is new.
 *
 * X-Finote-Seen: what the page has seen (its meta "seen"). Answer: {"finote": 1, "changed": 0 | 1}.
 * It does as little as possible: no session, no cookie, one row. And it says nothing about anybody: only who has
 * the account's current mark (32 random digits, other ones after every change) ever gets a "no".
 */
define('FINOTE_NO_SESSION', true);
require __DIR__ . '/app/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    $changed = still_seen((string) ($_SERVER['HTTP_X_FINOTE_SEEN'] ?? '')) ? 0 : 1;
    echo js_json(['finote' => 1, 'changed' => $changed]);
} catch (PDOException $e) {
    http_response_code(503);
    echo js_json(['finote' => 0]);
}
