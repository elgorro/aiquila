<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getId()
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string getModel()
 * @method void setModel(string $model)
 * @method int getInputTokens()
 * @method void setInputTokens(int $inputTokens)
 * @method int getOutputTokens()
 * @method void setOutputTokens(int $outputTokens)
 * @method string getRequestType()
 * @method void setRequestType(string $requestType)
 * @method int|null getConversationId()
 * @method void setConversationId(?int $conversationId)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int|null getCacheCreationTokens()
 * @method void setCacheCreationTokens(?int $cacheCreationTokens)
 * @method int|null getCacheReadTokens()
 * @method void setCacheReadTokens(?int $cacheReadTokens)
 * @method string|null getProvider()
 * @method void setProvider(?string $provider)
 * @method string|null getServiceTier()
 * @method void setServiceTier(?string $serviceTier)
 * @method string|null getSpeed()
 * @method void setSpeed(?string $speed)
 */
class UsageStat extends Entity {
    use InsertsFullRow;

    protected string $userId = '';
    protected string $model = '';
    protected int $inputTokens = 0;
    protected int $outputTokens = 0;
    protected string $requestType = '';
    protected ?int $conversationId = null;
    protected int $createdAt = 0;
    protected ?int $cacheCreationTokens = null;
    protected ?int $cacheReadTokens = null;
    /** Provider id (LLMProviderInterface::getId()); null on rows written before it was stored. */
    protected ?string $provider = null;
    /** Tier that served the request ('standard', 'priority', 'batch'); null when not reported. */
    protected ?string $serviceTier = null;
    /** Inference speed ('standard', 'fast'); null when not reported. */
    protected ?string $speed = null;

    public function __construct() {
        $this->addType('userId', 'string');
        $this->addType('model', 'string');
        $this->addType('inputTokens', 'integer');
        $this->addType('outputTokens', 'integer');
        $this->addType('requestType', 'string');
        $this->addType('conversationId', 'integer');
        $this->addType('createdAt', 'integer');
        $this->addType('cacheCreationTokens', 'integer');
        $this->addType('cacheReadTokens', 'integer');
        $this->addType('provider', 'string');
        $this->addType('serviceTier', 'string');
        $this->addType('speed', 'string');
        $this->markFieldsForInsert();
    }
}
