<?php
/**
 * Health check: answers "ok" when Finote can reach its database, "database unavailable" (503)
 * when it cannot. For deploy checks and uptime monitors. No session, no data, nothing else.
 */
define('FINOTE_NO_SESSION', true);
require __DIR__ . '/app/bootstrap.php';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
try {
    db()->query('SELECT 1');
    echo "ok\n";
} catch (Throwable $e) {
    http_response_code(503);
    echo "database unavailable\n";
}
