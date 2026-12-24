<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service;

/** A redirect of an MCP request that cannot be followed without losing the message. */
class McpRedirectException extends \RuntimeException {
    /** @param string|null $target The new address as McpEndpointGuard::displayUrl() gives it */
    public function __construct(
        string $message,
        public readonly ?string $target,
    ) {
        parent::__construct($message);
    }
}
