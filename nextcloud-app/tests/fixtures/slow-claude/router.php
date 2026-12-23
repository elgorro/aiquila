<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Router script for PHP's built-in web server: a Claude API that answers late.
 * ClaudeRequestTimeoutTest starts it. The first path segment picks the
 * behaviour; every request appends it to the file named by CLAUDE_TEST_LOG.
 *
 *   /hang        sends nothing for 4 seconds
 *   /overloaded  answers 529
 *   /slow-stream streams a ping every 0.5 seconds for 2.5 seconds
 */

$mode = explode('/', (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))[1];
file_put_contents((string)getenv('CLAUDE_TEST_LOG'), $mode . "\n", FILE_APPEND | LOCK_EX);

if ($mode === 'overloaded') {
    http_response_code(529);
    header('Content-Type: application/json');
    header('retry-after-ms: 1');
    echo json_encode(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']]);
    return;
}
if ($mode === 'slow-stream') {
    header('Content-Type: text/event-stream');
    for ($i = 0; $i < 5; $i++) {
        echo "event: ping\ndata: {\"type\":\"ping\"}\n\n";
        @ob_flush();
        flush();
        usleep(500_000);
    }
    return;
}
sleep(4);
