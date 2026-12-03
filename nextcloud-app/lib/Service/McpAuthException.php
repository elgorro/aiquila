<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service;

/**
 * The MCP server rejected a freshly refreshed access token, so the grant has
 * ended and the admin has to sign in again. Unlike other request failures it
 * says nothing about which protocol revision the server speaks.
 */
class McpAuthException extends \RuntimeException {
}
