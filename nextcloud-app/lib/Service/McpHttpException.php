<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service;

/** An HTTP error status an MCP server, or a proxy in front of it, answered with. */
class McpHttpException extends \RuntimeException {
    public function __construct(
        public readonly int $status,
        public readonly string $body,
    ) {
        parent::__construct("HTTP $status: " . $body);
    }
}
