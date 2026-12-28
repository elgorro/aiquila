<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service;

/**
 * A JSON-RPC error object an MCP server answered with (JSON-RPC 2.0 §5.1),
 * keeping its `code` and `data` so a caller can react to a specific error.
 */
class McpRpcException extends \RuntimeException {
    public function __construct(
        string $message,
        private ?int $rpcCode,
        private mixed $rpcData = null,
        private ?int $httpStatus = null,
    ) {
        parent::__construct($message);
    }

    /**
     * @param array<array-key, mixed> $error The JSON-RPC `error` member
     * @param int|null $httpStatus Prefixed to the message when the error came with an HTTP error status
     */
    public static function fromError(array $error, ?int $httpStatus = null): self {
        $code = is_int($error['code'] ?? null) ? $error['code'] : null;
        $message = is_string($error['message'] ?? null) ? $error['message'] : 'unknown';
        return new self(
            ($httpStatus !== null ? "HTTP $httpStatus: " : '')
                . 'JSON-RPC error' . ($code !== null ? ' ' . $code : '') . ': ' . $message,
            $code,
            $error['data'] ?? null,
            $httpStatus,
        );
    }

    public function getRpcCode(): ?int {
        return $this->rpcCode;
    }

    /** The HTTP error status the object came with, null for a 2xx or an SSE stream. */
    public function getHttpStatus(): ?int {
        return $this->httpStatus;
    }

    public function getRpcData(): mixed {
        return $this->rpcData;
    }
}
