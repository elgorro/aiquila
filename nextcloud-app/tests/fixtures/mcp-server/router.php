<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Router script for PHP's built-in web server: a minimal MCP server that can
 * redirect. McpClientHttpTest starts it. Every request is appended to the file
 * named by MCP_TEST_LOG, one JSON object per line.
 *
 *   /redirect?status=307&to=URL   answers with that status and Location
 *   /challenge?metadata=URL       answers 401 with that resource_metadata
 *   /status?code=N&body=TEXT     answers with that status and body
 *   /empty                        answers a JSON-RPC request, but has no tools
 *   /mcp, /internal               answer a JSON-RPC request
 */

$body = (string)file_get_contents('php://input');
$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
file_put_contents((string)getenv('MCP_TEST_LOG'), json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => $path,
    'host' => $_SERVER['HTTP_HOST'] ?? '',
    'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
    'body' => $body,
]) . "\n", FILE_APPEND | LOCK_EX);

if ($path === '/redirect') {
    header('Location: ' . $_GET['to'], true, (int)$_GET['status']);
    return;
}
if ($path === '/challenge') {
    header('WWW-Authenticate: Bearer resource_metadata="' . $_GET['metadata'] . '"', true, 401);
    return;
}
if ($path === '/status') {
    http_response_code((int)$_GET['code']);
    header('Content-Type: text/plain');
    echo $_GET['body'] ?? '';
    return;
}
if ($path !== '/mcp' && $path !== '/empty' && $path !== '/internal') {
    http_response_code(404);
    return;
}

$request = json_decode($body, true);
$result = match ($request['method'] ?? null) {
    'server/discover' => ['supportedVersions' => ['2026-07-28']],
    'tools/list' => ['tools' => $path === '/empty' ? [] : [['name' => 'ping', 'description' => 'Ping', 'inputSchema' => ['type' => 'object']]]],
    default => new stdClass(),
};
header('Content-Type: application/json');
echo json_encode(['jsonrpc' => '2.0', 'id' => $request['id'] ?? null, 'result' => $result]);
