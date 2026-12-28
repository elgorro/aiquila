<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service;

/** An MCP request that got no HTTP response at all. */
class McpTransportException extends \RuntimeException {
    /** The host answered that nothing listens on the port. */
    public const REFUSED = 'refused';
    public const DNS = 'dns';
    public const TLS = 'tls';
    /** Timeouts, missing routes, dropped connections. */
    public const OTHER = 'other';

    /** @param self::* $kind */
    public function __construct(
        public readonly string $kind,
        \Throwable $previous,
    ) {
        parent::__construct($previous->getMessage(), 0, $previous);
    }

    /** True when another request to the same address can only fail the same way. */
    public function isDefinite(): bool {
        return $this->kind !== self::OTHER;
    }
}
