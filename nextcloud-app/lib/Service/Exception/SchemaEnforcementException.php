<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service\Exception;

/**
 * The model never produced output that matches the requested JSON schema.
 * Models later than Claude 5.5 report this as a successful response with
 * `stop_reason: "schema_enforcement_failed"`, whose JSON can be cut short or
 * absent, so the response is discarded. The request itself is valid, and
 * sending it again can succeed.
 *
 * @see https://platform.claude.com/docs/en/build-with-claude/structured-outputs/output-that-never-matches
 */
class SchemaEnforcementException extends \RuntimeException {
    public const STOP_REASON = 'schema_enforcement_failed';
    public const MESSAGE = 'The model could not produce an answer in the requested format. Trying again can succeed.';

    /**
     * @param array<string, mixed> $usage the discarded answer is billed like any other
     */
    public function __construct(
        public readonly array $usage = [],
    ) {
        parent::__construct(self::MESSAGE);
    }

    /**
     * The error result, on the synchronous and the Batch API path alike.
     *
     * @return array{error: string, error_type: 'errored', usage: array<string, mixed>}
     */
    public function toResult(): array {
        return ['error' => $this->getMessage(), 'error_type' => 'errored', 'usage' => $this->usage];
    }
}
