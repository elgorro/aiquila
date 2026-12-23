<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service\Exception;

/**
 * A Claude request ran past the provider's request timeout.
 *
 * Deliberately not a PSR-18 ClientExceptionInterface: the Anthropic SDK retries
 * those, which would make the wait three times the configured limit and send a
 * request again that may already have been billed.
 */
class RequestTimeoutException extends \RuntimeException {
}
