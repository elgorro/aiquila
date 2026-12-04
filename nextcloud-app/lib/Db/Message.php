<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getId()
 * @method int getConversationId()
 * @method void setConversationId(int $conversationId)
 * @method string getRole()
 * @method void setRole(string $role)
 * @method string getContent()
 * @method void setContent(string $content)
 * @method int|null getInputTokens()
 * @method void setInputTokens(?int $inputTokens)
 * @method int|null getOutputTokens()
 * @method void setOutputTokens(?int $outputTokens)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int|null getCacheCreationTokens()
 * @method void setCacheCreationTokens(?int $cacheCreationTokens)
 * @method int|null getCacheReadTokens()
 * @method void setCacheReadTokens(?int $cacheReadTokens)
 * @method int|null getLatencyMs()
 * @method void setLatencyMs(?int $latencyMs)
 * @method string|null getCitations()
 * @method void setCitations(?string $citations)
 * @method string|null getDocuments()
 * @method void setDocuments(?string $documents)
 * @method string|null getThinkingSummary()
 * @method void setThinkingSummary(?string $thinkingSummary)
 * @method string|null getToolTrace()
 * @method void setToolTrace(?string $toolTrace)
 * @method string|null getReasoningContent()
 * @method void setReasoningContent(?string $reasoningContent)
 */
class Message extends Entity implements \JsonSerializable {
    use InsertsFullRow;

    protected int $conversationId = 0;
    protected string $role = '';
    protected string $content = '';
    protected ?int $inputTokens = null;
    protected ?int $outputTokens = null;
    protected int $createdAt = 0;
    protected ?int $cacheCreationTokens = null;
    protected ?int $cacheReadTokens = null;
    protected ?int $latencyMs = null;
    protected ?string $citations = null;
    protected ?string $documents = null;
    /** Readable summary of the model's thinking for an assistant message; null when it did not think. */
    protected ?string $thinkingSummary = null;
    /**
     * Tool blocks kept with the message, server-side only: on an assistant
     * answer the tool calls behind it (Service\ToolTrace), on a system row the
     * tool_addition / tool_removal blocks of that turn (Service\ToolChanges).
     */
    protected ?string $toolTrace = null;
    /**
     * The `reasoning_content` behind an assistant answer, server-side only:
     * DeepSeek wants it sent back on later requests with tools. Not
     * serialised; thinkingSummary is what the user sees.
     */
    protected ?string $reasoningContent = null;

    public function __construct() {
        $this->addType('conversationId', 'integer');
        $this->addType('role', 'string');
        $this->addType('content', 'string');
        $this->addType('inputTokens', 'integer');
        $this->addType('outputTokens', 'integer');
        $this->addType('createdAt', 'integer');
        $this->addType('cacheCreationTokens', 'integer');
        $this->addType('cacheReadTokens', 'integer');
        $this->addType('latencyMs', 'integer');
        $this->addType('citations', 'string');
        $this->addType('documents', 'string');
        $this->addType('thinkingSummary', 'string');
        $this->addType('toolTrace', 'string');
        $this->addType('reasoningContent', 'string');
        $this->markFieldsForInsert();
    }

    /**
     * @return array{id: int, conversationId: int, role: string, content: string, inputTokens: ?int, outputTokens: ?int, cacheCreationTokens: ?int, cacheReadTokens: ?int, latencyMs: ?int, citations: ?array<string, mixed>, documents: ?array<string, mixed>, thinkingSummary: ?string, createdAt: int}
     */
    public function jsonSerialize(): array {
        $citationsJson = $this->getCitations();
        $citations = null;
        if ($citationsJson !== null && $citationsJson !== '') {
            $decoded = json_decode($citationsJson, true);
            $citations = is_array($decoded) ? $decoded : null;
        }
        $documentsJson = $this->getDocuments();
        $documents = null;
        if ($documentsJson !== null && $documentsJson !== '') {
            $decodedDocs = json_decode($documentsJson, true);
            $documents = is_array($decodedDocs) ? $decodedDocs : null;
        }
        return [
            'id' => $this->getId(),
            'conversationId' => $this->getConversationId(),
            'role' => $this->getRole(),
            'content' => $this->getContent(),
            'inputTokens' => $this->getInputTokens(),
            'outputTokens' => $this->getOutputTokens(),
            'cacheCreationTokens' => $this->getCacheCreationTokens(),
            'cacheReadTokens' => $this->getCacheReadTokens(),
            'latencyMs' => $this->getLatencyMs(),
            'citations' => $citations,
            'documents' => $documents,
            'thinkingSummary' => $this->getThinkingSummary(),
            'createdAt' => $this->getCreatedAt(),
        ];
    }
}
