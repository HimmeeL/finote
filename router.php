<?php
/**
 * Router for PHP's built-in server (php -S 127.0.0.1:8090 router.php), for working on Finote.
 * Serves only the public parts of the app; code, config, database scripts and logs stay private
 * (the same job the .htaccess files do under Apache).
 */
// Answer only requests addressed to this computer by name, so a web page on another site cannot
// reach this local server through a "DNS rebinding" trick (its requests carry its own host name).
$host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
if (!preg_match('/^(127\.0\.0\.1|localhost|\[::1\])(:\d{1,5})?$/', $host)) {
    http_response_code(421);
    header('Content-Type: text/plain');
    exit('Misdirected request');
}

$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));

// AI apps (MCP): the same addresses as in .htaccess
$aiRoutes = [
    '#^/mcp/?$#'                                        => ['mcp.php', []],
    '#^/\.well-known/oauth-protected-resource/mcp/$#'    => ['oauth/metadata.php', ['doc' => 'resource', 'slash' => '1']],
    '#^/\.well-known/oauth-protected-resource(/mcp)?$#'  => ['oauth/metadata.php', ['doc' => 'resource']],
    '#^/\.well-known/oauth-authorization-server/?$#'     => ['oauth/metadata.php', ['doc' => 'server']],
];
foreach ($aiRoutes as $re => [$file, $get]) {
    if (preg_match($re, $path)) {
        $_GET = $get + $_GET;
        require __DIR__ . '/' . $file;
        return true;
    }
}
$private = '#^/(app|config|database|desktop|mail|storage|docker|router\.php|Dockerfile|.*\.(sql|md|log|ps1|cs|ini|json|lock|exe|sh|ya?ml)$)|/\.#i';
if (preg_match($private, $path) || str_contains($path, '..')) {
    http_response_code(404);
    header('Content-Type: text/plain');
    exit('Not found');
}
return false;
