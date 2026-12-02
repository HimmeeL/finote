<?php
/**
 * Router for PHP's built-in server (php -S 127.0.0.1:8090 router.php), used by Finote.exe.
 * Serves only the public parts of the app; code, config, database scripts and logs stay private
 * (the same job the .htaccess files do under Apache).
 */
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
$private = '#^/(app|config|database|launcher|storage|docker|router\.php|Dockerfile|.*\.(sql|md|log|ps1|cs|ini|json|lock|exe|sh|ya?ml)$)|/\.#i';
if (preg_match($private, $path) || str_contains($path, '..')) {
    http_response_code(404);
    header('Content-Type: text/plain');
    exit('Not found');
}
return false;
