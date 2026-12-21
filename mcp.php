<?php
/**
 * Finote's MCP server (Model Context Protocol): the address AI apps such as Claude connect to,
 * https://<this site>/mcp (.htaccess and router.php send /mcp here). See app/mcp.php for the
 * protocol and the tools, app/ai.php for signing in.
 */
define('FINOTE_NO_SESSION', true);
require __DIR__ . '/app/bootstrap.php';
require __DIR__ . '/app/ai.php';
require __DIR__ . '/app/mcp.php';

mcp_serve();
