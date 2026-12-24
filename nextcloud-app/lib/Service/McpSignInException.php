<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service;

/**
 * An MCP sign-in that failed for a reason the admin can act on.
 *
 * $publicMessage is shown in the settings, so it is written by the app and
 * holds no path, request or credential. getMessage() goes to the log and may
 * say more.
 */
class McpSignInException extends \RuntimeException {
    public function __construct(
        public readonly string $publicMessage,
        ?string $logMessage = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($logMessage ?? $publicMessage, 0, $previous);
    }
}
