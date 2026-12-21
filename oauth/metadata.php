<?php
/**
 * Sign-in discovery for AI apps (see app/ai.php), reached through .htaccess / router.php:
 *   /.well-known/oauth-protected-resource[/mcp]  -> ?doc=resource (RFC 9728)
 *   /.well-known/oauth-authorization-server      -> ?doc=server   (RFC 8414)
 */
define('FINOTE_NO_SESSION', true);
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/ai.php';

if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    ai_json(405, ['error' => 'method_not_allowed'], ['Allow: GET']);
}
if (ai_origin() === '') {
    ai_json(400, ['error' => 'invalid_request']);
}
if (($_GET['doc'] ?? '') === 'server') {
    ai_json(200, ai_server_metadata());
}
ai_json(200, ai_resource_metadata(($_GET['slash'] ?? '') === '1'));
